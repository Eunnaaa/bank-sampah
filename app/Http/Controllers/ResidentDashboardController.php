<?php

namespace App\Http\Controllers;

use App\Actions\DonateBalanceAction;
use App\Actions\ExportResidentDataAction;
use App\Actions\SubmitDepositRequestAction;
use App\Http\Requests\AuthorizeWithdrawalRequest;
use App\Http\Requests\UpdateResidentProfileRequest;
use App\Models\AuditLog;
use App\Models\CollectionSchedule;
use App\Models\DepositRequest;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\WasteCategory;
use App\Services\DisbursementService;
use App\Services\PinLockout;
use App\Services\QrCodeService;
use App\Services\WithdrawalLimitService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ResidentDashboardController extends Controller
{
    private function getResident(Request $request): Profile
    {
        /** @var Profile $resident */
        $resident = $request->attributes->get('resident')
            ?? Profile::findOrFail($request->session()->get('resident_id'));

        return $resident;
    }

    public function dashboard(Request $request): View
    {
        $resident = $this->getResident($request);

        $recentTransactions = $resident->transactions()->posted()
            ->with(['items.category', 'officer'])
            ->orderByPostedAt()
            ->take(5)
            ->get();

        $categoryBreakdown = $resident->category_breakdown;

        // QR Code Payload & SVG
        $qrPayload = json_encode([
            'system' => 'SI_BANK_SAMPAH',
            'id' => $resident->id,
            'name' => $resident->full_name,
            'phone' => $resident->phone_number,
            'zone' => $resident->household_code,
        ], JSON_UNESCAPED_SLASHES);

        $qrCodeSvg = QrCodeService::generateSvg("BS:{$resident->phone_number}", 5, '#173f35', '#ffffff');

        // Peringkat Warga di Lingkungan RT (kueri kalkulasi langsung tanpa memuat array seluruh id)
        $residentRank = Profile::forTenant($resident->tenant_id)->where('role', 'resident')->active()
            ->where('balance', '>', $resident->balance)
            ->count() + 1;
        $totalResidents = Profile::forTenant($resident->tenant_id)->where('role', 'resident')->active()
            ->count();

        // Tren Penimbangan 7 Hari Terakhir Nasabah (2 kueri berindeks)
        $timezone = config('app.business_timezone');
        $now = Carbon::now($timezone);
        $start7Days = $now->copy()->subDays(6)->startOfDay();

        $weekDeposits = $resident->transactions()->activeDeposit()
            ->where('created_at', '>=', $start7Days->utc())
            ->with(['items' => fn ($q) => $q->inKilograms()->select('transaction_id', 'weight')])
            ->get(['id', 'total_amount', 'created_at']);

        $dailyWeights = [];
        foreach ($weekDeposits as $tx) {
            $dayKey = $tx->created_at->timezone($timezone)->format('Y-m-d');
            $dailyWeights[$dayKey] = ($dailyWeights[$dayKey] ?? 0.0) + (float) $tx->items->sum('weight');
        }

        $chartDays = collect(range(6, 0))->map(function ($daysAgo) use ($now, $dailyWeights) {
            $day = $now->copy()->subDays($daysAgo);
            $date = $day->format('Y-m-d');
            $label = $day->translatedFormat('D, d/m');

            return [
                'date' => $date,
                'label' => $label,
                'weight' => round($dailyWeights[$date] ?? 0.0, 1),
            ];
        });

        // Arus Kas Tabungan Keluarga (1 kueri agregasi)
        $cashflow = $resident->transactions()->posted()
            ->selectRaw("
                coalesce(sum(case when type = 'deposit' then total_amount else 0 end), 0) as deposit_amount,
                coalesce(sum(case when type = 'withdrawal' then total_amount else 0 end), 0) as withdrawal_amount,
                count(case when type = 'deposit' and reversal_of_id is null then 1 end) as deposit_count,
                count(case when type = 'withdrawal' and reversal_of_id is null then 1 end) as withdrawal_count
            ")
            ->first();

        $totalDepositAmount = (int) ($cashflow->deposit_amount ?? 0);
        $totalWithdrawalAmount = (int) ($cashflow->withdrawal_amount ?? 0);
        $totalDepositCount = (int) ($cashflow->deposit_count ?? 0);
        $totalWithdrawalCount = (int) ($cashflow->withdrawal_count ?? 0);

        // Komoditas Aktif & Harga Terkini
        $activeCategories = WasteCategory::forTenant($resident->tenant_id)->where('is_active', true)
            ->orderBy('name')
            ->take(6)
            ->get();

        $nextSchedule = CollectionSchedule::forTenant($resident->tenant_id)->upcoming()->first();

        return view('warga.dashboard', [
            'nextSchedule' => $nextSchedule,
            'resident' => $resident,
            'recentTransactions' => $recentTransactions,
            'categoryBreakdown' => $categoryBreakdown,
            'qrCodeSvg' => $qrCodeSvg,
            'qrPayload' => $qrPayload,
            'residentRank' => $residentRank,
            'totalResidents' => $totalResidents,
            'chartDays' => $chartDays,
            'totalDepositAmount' => $totalDepositAmount,
            'totalWithdrawalAmount' => $totalWithdrawalAmount,
            'totalDepositCount' => $totalDepositCount,
            'totalWithdrawalCount' => $totalWithdrawalCount,
            'pendingWithdrawalAmount' => (int) $resident->transactions()->pendingPayout()->sum('total_amount'),
            'activeCategories' => $activeCategories,
        ]);
    }

    public function showTransaction(Request $request, string $id): JsonResponse
    {
        $resident = $this->getResident($request);

        $tx = $resident->transactions()->posted()
            ->with(['resident', 'officer', 'items.category'])
            ->findOrFail($id);

        $data = $tx->receiptData();

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    public function riwayat(Request $request): View
    {
        $request->validate([
            'period' => 'nullable|in:all,month,3months,year',
            'type' => 'nullable|in:all,deposit,withdrawal',
            'q' => 'nullable|string|max:255',
        ]);

        $resident = $this->getResident($request);

        $type = (string) $request->input('type', 'all');
        $period = (string) $request->input('period', 'all');
        $query = trim((string) $request->input('q', ''));

        $txQuery = $resident->transactions()->posted()->with(['items.category', 'officer']);

        if (in_array($type, ['deposit', 'withdrawal'])) {
            $txQuery->where('type', $type);
        }

        $txQuery->inPeriod($period);

        if (! empty($query)) {
            $pattern = $this->containsPattern($query);
            $txQuery->where(function ($q) use ($pattern) {
                $q->whereLike('notes', $pattern)
                    ->orWhereHas('items.category', function ($cq) use ($pattern) {
                        $cq->whereLike('name', $pattern);
                    });
            });
        }

        $summaryQuery = clone $txQuery;
        $transactions = $txQuery->orderByPostedAt()->paginate(10)->withQueryString();
        $totalDeposited = (int) (clone $summaryQuery)->where('type', 'deposit')->sum('total_amount');
        $totalWithdrawn = (int) (clone $summaryQuery)->where('type', 'withdrawal')->sum('total_amount');

        return view('warga.riwayat', [
            'resident' => $resident,
            'transactions' => $transactions,
            'type' => $type,
            'period' => $period,
            'query' => $query,
            'totalDeposited' => $totalDeposited,
            'totalWithdrawn' => $totalWithdrawn,
        ]);
    }

    public function katalog(Request $request): View
    {
        $resident = $this->getResident($request);

        $categories = WasteCategory::forTenant($resident->tenant_id)->where('is_active', true)
            ->orderBy('name')
            ->get();

        return view('warga.katalog', [
            'resident' => $resident,
            'categories' => $categories,
        ]);
    }

    public function profil(Request $request): View
    {
        $resident = $this->getResident($request);

        $qrData = [
            'system' => 'SI_BANK_SAMPAH',
            'resident_id' => $resident->id,
            'full_name' => $resident->full_name,
            'phone' => $resident->phone_number,
            'address' => $resident->household_code,
            'balance' => $resident->balance,
            'status' => 'ACTIVE',
        ];

        $qrCodeSvg = QrCodeService::generateSvg("BS:{$resident->phone_number}", 6, '#173f35', '#ffffff');

        return view('warga.profil', [
            'resident' => $resident,
            'qrCodeSvg' => $qrCodeSvg,
            'qrPayload' => json_encode($qrData, JSON_UNESCAPED_SLASHES),
            'qrData' => $qrData,
            'hasPendingPayout' => $resident->transactions()->pendingPayout()->exists(),
        ]);
    }

    public function pencairan(Request $request, WithdrawalLimitService $limits): View
    {
        $resident = $this->getResident($request);
        $tenant = Tenant::findOrFail($resident->tenant_id);
        $approval = $resident->withdrawal_approval;
        $expiresAt = $approval ? CarbonImmutable::parse($approval['expires_at']) : null;

        return view('warga.pencairan', [
            'resident' => $resident,
            'activeApproval' => $expiresAt?->isFuture() ? [
                'amount' => (int) $approval['amount'],
                'channel' => DisbursementService::CHANNELS[$approval['channel'] ?? 'tunai'] ?? DisbursementService::CHANNELS['tunai'],
                'expires_at' => $expiresAt->timezone(config('app.business_timezone')),
            ] : null,
            'withdrawals' => $resident->transactions()->where('type', 'withdrawal')->latest()->orderByDesc('id')->paginate(10),
            'tenant' => $tenant,
            'remainingToday' => $limits->remainingToday($tenant, $resident),
            'banks' => DisbursementService::BANKS,
            'ewallets' => DisbursementService::EWALLETS,
        ]);
    }

    public function schedules(Request $request): View
    {
        $resident = $this->getResident($request);

        return view('warga.jadwal', [
            'resident' => $resident,
            'schedules' => CollectionSchedule::forTenant($resident->tenant_id)->upcoming()->get(),
        ]);
    }

    public function notifications(Request $request): View
    {
        $resident = $this->getResident($request);
        $notifications = $resident->notifications()->latest()->take(30)->get();
        $resident->unreadNotifications()->update(['read_at' => now()]);

        return view('warga.pemberitahuan', ['resident' => $resident, 'notifications' => $notifications]);
    }

    public function donate(Request $request, DonateBalanceAction $action): RedirectResponse
    {
        $validated = $request->validateWithBag('donation', [
            'amount' => ['required', 'integer', 'min:1'],
            'current_pin' => ['required', 'digits:4'],
        ], ['current_pin.digits' => 'PIN harus terdiri dari 4 digit angka.']);

        $donation = $action->execute($this->getResident($request), (int) $validated['amount'], $validated['current_pin']);

        return back()->with('success', 'Terima kasih. Sedekah Rp '.number_format($donation->total_amount, 0, ',', '.').' sudah masuk ke kas RT.');
    }

    public function revokeWithdrawalApproval(Request $request): RedirectResponse
    {
        return DB::transaction(function () use ($request): RedirectResponse {
            $resident = Profile::where('role', 'resident')->lockForUpdate()->findOrFail($this->getResident($request)->id);
            if ($resident->withdrawal_approval === null) {
                return back()->with('info', 'Tidak ada kode persetujuan yang aktif.');
            }

            $resident->withdrawal_approval = null;
            $resident->save();

            AuditLog::create([
                'actor_id' => $resident->id,
                'tenant_id' => $resident->tenant_id,
                'actor_name' => $resident->full_name,
                'action' => 'RESIDENT_REVOKE_WITHDRAWAL_APPROVAL',
                'target_type' => 'profile',
                'target_id' => $resident->id,
                'details' => 'Nasabah membatalkan kode persetujuan pencairan yang belum dipakai.',
                'ip_address' => $request->ip(),
            ]);

            return back()->with('success', 'Kode persetujuan dibatalkan. Pengurus tidak dapat lagi memakainya.');
        });
    }

    public function exportData(Request $request, ExportResidentDataAction $action): JsonResponse
    {
        $filename = 'data-saya-'.now(config('app.business_timezone'))->format('Ymd-His').'.json';

        return response()->json($action->execute($this->getResident($request)), 200, [
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function authorizeWithdrawal(AuthorizeWithdrawalRequest $request, PinLockout $pinLockout, WithdrawalLimitService $limits): RedirectResponse
    {
        $validated = $request->validated();

        $channel = $validated['channel'] ?? 'tunai';
        $provider = $validated['provider'] ?? null;
        $accountNumber = $validated['account_number'] ?? null;
        $accountHolder = $validated['account_holder'] ?? null;

        $channelLabel = DisbursementService::formatChannelLabel($channel, $provider, $accountNumber, $accountHolder);

        $pinError = null;
        $code = DB::transaction(function () use ($request, $validated, $channel, $provider, $accountNumber, $accountHolder, $channelLabel, $pinLockout, $limits, &$pinError): ?string {
            $resident = Profile::where('role', 'resident')->active()->lockForUpdate()->findOrFail($this->getResident($request)->id);
            if (! $pinLockout->verify($resident, $validated['current_pin'])) {
                $pinError = $pinLockout->lockMessage($resident) ?? 'PIN saat ini tidak sesuai.';

                return null;
            }
            if (! $resident->withdrawal_key_hash || ! Hash::check($validated['withdrawal_key'], $resident->withdrawal_key_hash)) {
                throw ValidationException::withMessages(['withdrawal_key' => $resident->withdrawal_key_hash
                    ? 'Kunci pencairan tidak sesuai.'
                    : 'Kunci pencairan belum diterbitkan. Temui petugas RT dengan membawa kartu identitas.']);
            }
            if ($validated['amount'] > $resident->balance) {
                throw ValidationException::withMessages(['amount' => 'Saldo tidak mencukupi.']);
            }
            if ($limitError = $limits->violation(Tenant::findOrFail($resident->tenant_id), $resident, (int) $validated['amount'])) {
                throw ValidationException::withMessages(['amount' => $limitError]);
            }

            $code = strtoupper(Str::random(12));
            $resident->withdrawal_approval = [
                'code_hash' => hash('sha256', $code),
                'amount' => (int) $validated['amount'],
                'channel' => $channel,
                'provider' => $provider,
                'account_number' => $accountNumber,
                'account_holder' => $accountHolder,
                'channel_label' => $channelLabel,
                'approved_at' => now()->toIso8601String(),
                'expires_at' => now()->addMinutes(10)->toIso8601String(),
            ];
            $resident->save();

            AuditLog::create([
                'actor_id' => $resident->id,
                'tenant_id' => $resident->tenant_id,
                'actor_name' => $resident->full_name,
                'action' => 'AUTHORIZE_WITHDRAWAL',
                'target_type' => 'profile',
                'target_id' => $resident->id,
                'details' => 'Persetujuan warga untuk pencairan Rp '.number_format((int) $validated['amount'], 0, ',', '.').' · '.DisbursementService::CHANNELS[$channel],
                'ip_address' => $request->ip(),
            ]);

            return $code;
        });

        if ($code === null) {
            throw ValidationException::withMessages(['current_pin' => $pinError]);
        }

        return back()
            ->with('withdrawal_code', $code)
            ->with('withdrawal_amount', (int) $validated['amount'])
            ->with('withdrawal_channel_label', DisbursementService::CHANNELS[$channel])
            ->with('withdrawal_channel', $channel);
    }

    public function setoran(Request $request): View
    {
        $resident = $this->getResident($request);
        $allCategories = WasteCategory::forTenant($resident->tenant_id)->orderBy('name')
            ->get(['id', 'name', 'unit', 'price_per_unit', 'is_active']);
        $depositRequests = DepositRequest::where('resident_id', $resident->id)
            ->with('transaction:id,total_amount')
            ->latest()->orderByDesc('id')->take(10)->get();

        return view('warga.setoran', [
            'resident' => $resident,
            'categories' => $allCategories->where('is_active', true)->values(),
            'categoriesById' => $allCategories->keyBy('id'),
            'pendingRequest' => $depositRequests->firstWhere('status', DepositRequest::STATUS_PENDING),
            'depositRequests' => $depositRequests,
        ]);
    }

    public function submitDeposit(Request $request, SubmitDepositRequestAction $action): RedirectResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'items.*.category_id' => ['required', 'uuid', 'distinct:ignore_case'],
            'items.*.weight' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:99999.99'],
            'notes' => ['nullable', 'string', 'max:255'],
        ], [
            'items.required' => 'Tambahkan minimal satu jenis sampah.',
            'items.max' => 'Maksimal 20 jenis sampah dalam satu pengajuan.',
            'items.*.category_id.required' => 'Pilih jenis sampah.',
            'items.*.category_id.uuid' => 'Pilih jenis sampah dari katalog.',
            'items.*.category_id.distinct' => 'Jenis sampah yang sama cukup ditulis sekali.',
            'items.*.weight.required' => 'Isi perkiraan bobot setiap jenis sampah.',
            'items.*.weight.numeric' => 'Perkiraan bobot harus berupa angka.',
            'items.*.weight.decimal' => 'Perkiraan bobot maksimal 2 angka di belakang koma.',
            'items.*.weight.min' => 'Perkiraan bobot minimal 0,01.',
            'items.*.weight.max' => 'Perkiraan bobot terlalu besar.',
            'notes.max' => 'Catatan maksimal 255 karakter.',
        ]);

        $action->execute($this->getResident($request), $validated['items'], $validated['notes'] ?? null);

        return redirect()->route('warga.deposits.index')
            ->with('success', 'Pengajuan setoran terkirim. Bawa sampah Anda ke pos timbang. Saldo masuk setelah petugas menimbang dan menyetujuinya.');
    }

    public function cancelDeposit(Request $request, string $id): RedirectResponse
    {
        return DB::transaction(function () use ($request, $id): RedirectResponse {
            $resident = $this->getResident($request);
            $depositRequest = DepositRequest::where('resident_id', $resident->id)->pending()->lockForUpdate()->findOrFail($id);
            $depositRequest->update(['status' => DepositRequest::STATUS_CANCELLED]);

            AuditLog::create([
                'actor_id' => $resident->id,
                'tenant_id' => $resident->tenant_id,
                'actor_name' => $resident->full_name,
                'action' => 'RESIDENT_CANCEL_DEPOSIT_REQUEST',
                'target_type' => 'deposit_request',
                'target_id' => $depositRequest->id,
                'details' => 'Nasabah membatalkan pengajuan setoran sebelum ditimbang.',
                'ip_address' => $request->ip(),
            ]);

            return back()->with('success', 'Pengajuan setoran dibatalkan.');
        });
    }

    public function updateProfile(UpdateResidentProfileRequest $request, PinLockout $pinLockout): RedirectResponse
    {
        $validated = $request->safe()->only(['full_name', 'phone_number', 'house_number']);
        $pin = (string) $request->validated('current_pin');
        $labels = ['full_name' => 'Nama', 'phone_number' => 'WhatsApp', 'house_number' => 'Nomor rumah'];

        $pinError = null;
        try {
            $changes = DB::transaction(function () use ($request, $validated, $pin, $labels, $pinLockout, &$pinError): ?string {
                $resident = Profile::where('role', 'resident')->lockForUpdate()->findOrFail($this->getResident($request)->id);
                $resident->fill($validated);

                if ($resident->isDirty('phone_number') && ! $pinLockout->verify($resident, $pin)) {
                    $pinError = $pinLockout->lockMessage($resident) ?? 'PIN yang Anda masukkan salah.';

                    return null;
                }

                $changes = collect($resident->getDirty())
                    ->map(fn (string $value, string $field): string => "{$labels[$field]}: {$resident->getOriginal($field)} → {$value}")
                    ->implode('; ');

                if ($changes === '') {
                    return '';
                }

                $resident->save();

                AuditLog::create([
                    'actor_id' => $resident->id,
                    'tenant_id' => $resident->tenant_id,
                    'actor_name' => $resident->full_name,
                    'action' => 'RESIDENT_UPDATE_PROFILE',
                    'target_type' => 'profile',
                    'target_id' => $resident->id,
                    'details' => "Nasabah memperbarui data diri. {$changes}",
                    'ip_address' => $request->ip(),
                ]);

                return $changes;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['phone_number' => 'Nomor WhatsApp sudah terdaftar di akun lain.'])->errorBag('profile');
        }

        if ($changes === null) {
            throw ValidationException::withMessages(['current_pin' => $pinError])->errorBag('profile');
        }

        return $changes === ''
            ? back()->with('info', 'Tidak ada perubahan pada data diri Anda.')
            : back()->with('success', 'Data diri Anda berhasil diperbarui.');
    }

    public function deactivate(Request $request, PinLockout $pinLockout): RedirectResponse
    {
        $validated = $request->validateWithBag('deactivation', [
            'current_pin' => 'required|digits:4',
            'confirm_deactivation' => 'accepted',
        ], [
            'current_pin.required' => 'Masukkan PIN Anda untuk menonaktifkan akun.',
            'current_pin.digits' => 'PIN harus terdiri dari 4 digit angka.',
            'confirm_deactivation.accepted' => 'Centang pernyataan persetujuan untuk melanjutkan.',
        ]);

        $errors = DB::transaction(function () use ($request, $validated, $pinLockout): ?array {
            $resident = Profile::where('role', 'resident')->lockForUpdate()->findOrFail($this->getResident($request)->id);

            if ($resident->balance > 0) {
                return ['account' => 'Saldo Anda masih Rp '.number_format((int) $resident->balance, 0, ',', '.').'. Cairkan seluruh saldo sebelum menonaktifkan akun.'];
            }

            if ($resident->transactions()->pendingPayout()->exists()) {
                return ['account' => 'Masih ada pencairan yang menunggu penyaluran dana. Tunggu sampai pengurus RT menyelesaikannya.'];
            }

            if (! $pinLockout->verify($resident, $validated['current_pin'])) {
                return ['current_pin' => $pinLockout->lockMessage($resident) ?? 'PIN yang Anda masukkan salah.'];
            }

            DepositRequest::where('resident_id', $resident->id)->pending()->update(['status' => DepositRequest::STATUS_CANCELLED]);

            $resident->forceFill([
                'deactivated_at' => now(),
                'session_version' => (string) Str::uuid(),
                'withdrawal_approval' => null,
                'activation_token_hash' => null,
                'activation_expires_at' => null,
            ])->save();

            AuditLog::create([
                'actor_id' => $resident->id,
                'tenant_id' => $resident->tenant_id,
                'actor_name' => $resident->full_name,
                'action' => 'RESIDENT_DEACTIVATED',
                'target_type' => 'profile',
                'target_id' => $resident->id,
                'details' => 'Nasabah menonaktifkan akunnya sendiri. Riwayat transaksi tetap disimpan.',
                'ip_address' => $request->ip(),
            ]);

            return null;
        });

        if ($errors !== null) {
            throw ValidationException::withMessages($errors)->errorBag('deactivation');
        }

        Auth::logout();
        $request->session()->forget('resident_id');
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('warga.login')->with('info', 'Akun nasabah Anda telah dinonaktifkan. Riwayat transaksi tetap disimpan oleh pengurus RT.');
    }

    public function changePin(Request $request, PinLockout $pinLockout): RedirectResponse
    {
        return DB::transaction(function () use ($request, $pinLockout): RedirectResponse {
            $resident = Profile::where('role', 'resident')->lockForUpdate()->findOrFail($this->getResident($request)->id);

            $request->validate([
                'current_pin' => 'required|digits:4',
                'new_pin' => 'required|digits:4|confirmed',
            ], [
                'current_pin.digits' => 'PIN saat ini harus terdiri dari 4 digit.',
                'new_pin.digits' => 'PIN baru harus terdiri dari 4 digit.',
                'new_pin.confirmed' => 'Konfirmasi PIN baru tidak cocok.',
            ]);

            if (! $pinLockout->verify($resident, (string) $request->input('current_pin'))) {
                return back()->with('error', $pinLockout->lockMessage($resident) ?? 'PIN saat ini yang Anda masukkan salah.');
            }

            $resident->update([
                'pin_hash' => Hash::make((string) $request->input('new_pin')),
            ]);

            AuditLog::create([
                'id' => Str::uuid(),
                'actor_id' => $resident->id,
                'tenant_id' => $resident->tenant_id,
                'actor_name' => $resident->full_name,
                'action' => 'RESIDENT_CHANGE_PIN',
                'target_type' => 'profile',
                'target_id' => $resident->id,
                'details' => 'Nasabah mengganti PIN keamanan akun secara mandiri.',
                'ip_address' => $request->ip(),
            ]);

            $request->session()->put('session_version', $resident->session_version);

            return back()->with('success', 'PIN keamanan Anda berhasil diperbarui!');
        });
    }
}
