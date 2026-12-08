<?php

namespace App\Http\Controllers;

use App\Actions\CashWithdrawalAction;
use App\Actions\DonateBalanceAction;
use App\Actions\ExportResidentDataAction;
use App\Actions\PayoutAccountAction;
use App\Actions\SubmitDepositRequestAction;
use App\Http\Requests\AuthorizeWithdrawalRequest;
use App\Http\Requests\UpdatePayoutAccountRequest;
use App\Http\Requests\UpdateResidentProfileRequest;
use App\Models\AuditLog;
use App\Models\CollectionSchedule;
use App\Models\DepositRequest;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\WasteCategory;
use App\Rules\StrongPin;
use App\Services\CollectionCalendar;
use App\Services\DepositTrend;
use App\Services\DisbursementService;
use App\Services\PinLockout;
use App\Services\QrCodeService;
use App\Services\WithdrawalLimitService;
use App\Services\XlsxWorkbook;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

class ResidentDashboardController extends Controller
{
    private function getResident(Request $request): Profile
    {
        /** @var Profile $resident */
        $resident = $request->attributes->get('resident')
            ?? Profile::findOrFail($request->session()->get('resident_id'));

        return $resident;
    }

    public function dashboard(Request $request, DepositTrend $depositTrend): View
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

        $ranks = Profile::forTenant($resident->tenant_id)->where('role', 'resident')->active()->toBase()
            ->selectRaw('count(*) as residents, count(case when balance > ? then 1 end) as ahead', [$resident->balance])
            ->first();
        $residentRank = (int) $ranks->ahead + 1;
        $totalResidents = (int) $ranks->residents;

        $now = CarbonImmutable::now(config('app.business_timezone'));
        $dailyTotals = $depositTrend->lastSevenDays($resident->transactions()->getQuery(), $now);
        $chartDays = collect(range(6, 0))->map(function (int $daysAgo) use ($now, $dailyTotals): array {
            $day = $now->subDays($daysAgo);
            $date = $day->format('Y-m-d');

            return [
                'date' => $date,
                'label' => $day->translatedFormat('D, d/m'),
                'weight' => round((float) ($dailyTotals->get($date)?->weight ?? 0), 1),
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
        // Tidak bisa digabung ke agregat arus kas: posted() justru mengecualikan payout pending.
        $pendingWithdrawalAmount = (int) $resident->transactions()->pendingPayout()->sum('total_amount');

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
            'pendingWithdrawalAmount' => $pendingWithdrawalAmount,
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
        $filters = $this->riwayatFilters($request);
        $resident = $this->getResident($request);
        $txQuery = $this->riwayatTransactions($resident, $filters);

        $totals = (clone $txQuery)->toBase()->selectRaw("
            sum(case when type = 'deposit' then total_amount end) as deposited,
            sum(case when type = 'withdrawal' then total_amount end) as withdrawn
        ")->first();

        return view('warga.riwayat', [
            'resident' => $resident,
            'transactions' => $txQuery->orderByPostedAt()->paginate(10)->withQueryString(),
            'type' => $filters['type'],
            'period' => $filters['period'],
            'query' => $filters['q'],
            'totalDeposited' => (int) $totals->deposited,
            'totalWithdrawn' => (int) $totals->withdrawn,
        ]);
    }

    public function exportRiwayat(Request $request, XlsxWorkbook $workbook): BinaryFileResponse|StreamedResponse|RedirectResponse
    {
        $filters = $this->riwayatFilters($request);

        if (! class_exists(ZipArchive::class)) {
            return redirect()->route('warga.riwayat', $filters)
                ->with('error', 'Ekspor Excel memerlukan ekstensi ZIP pada server.');
        }

        $filename = 'buku_mutasi_'.now(config('app.business_timezone'))->format('Ymd_His').'.xlsx';
        $headers = [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ];

        if ($request->isMethod('HEAD')) {
            return response()->streamDownload(static function (): void {}, $filename, $headers);
        }

        $transactions = $this->riwayatTransactions($this->getResident($request), $filters)->orderByPostedAt()->get();
        $rows = $transactions->lazy()->map(fn (Transaction $tx): array => [
            $tx->posted_at->copy()->timezone(config('app.business_timezone')),
            $tx->reversal_of_id ? $tx->reversalLabel() : ($tx->type === 'deposit' ? 'Setoran Masuk' : $tx->withdrawalChannelLabel()),
            $tx->items->map(fn (TransactionItem $item): string => ($item->category?->name ?? 'Komoditas').': '.$item->weight.' '.$item->category?->unit)->implode(' · '),
            $tx->increasesBalance() ? abs($tx->total_amount) : -abs($tx->total_amount),
            $tx->balance_after,
            $tx->officer?->full_name ?? 'Petugas RT',
            $tx->notes,
        ]);

        $path = $workbook->write(resource_path('mutasi-warga.xlsx'), ['Mutasi' => $rows]);

        return response()->download($path, $filename, $headers)->setPrivate()->deleteFileAfterSend();
    }

    /** @return array{type: string, period: string, q: string} */
    private function riwayatFilters(Request $request): array
    {
        $validated = $request->validate([
            'period' => 'nullable|in:all,month,3months,year',
            'type' => 'nullable|in:all,deposit,withdrawal',
            'q' => 'nullable|string|max:255',
        ]);

        return [
            'type' => $validated['type'] ?? 'all',
            'period' => $validated['period'] ?? 'all',
            'q' => trim($validated['q'] ?? ''),
        ];
    }

    /**
     * @param  array{type: string, period: string, q: string}  $filters
     * @return Builder<Transaction>
     */
    private function riwayatTransactions(Profile $resident, array $filters): Builder
    {
        $txQuery = $resident->transactions()->getQuery()->posted()->with(['items.category', 'officer']);

        if ($filters['type'] !== 'all') {
            $txQuery->where('type', $filters['type']);
        }

        $txQuery->inPeriod($filters['period']);

        if ($filters['q'] !== '') {
            $pattern = $this->containsPattern($filters['q']);
            $txQuery->where(fn (Builder $query): Builder => $query->whereLike('notes', $pattern)
                ->orWhereHas('items.category', fn (Builder $categories): Builder => $categories->whereLike('name', $pattern)));
        }

        return $txQuery;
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
            'hasPendingPayout' => $resident->transactions()->activePayout()->exists(),
        ]);
    }

    public function pencairan(Request $request, WithdrawalLimitService $limits): View
    {
        $resident = $this->getResident($request);
        $tenant = Tenant::findOrFail($resident->tenant_id);
        $activePayout = $resident->transactions()->activePayout()->latest()->orderByDesc('id')->first();
        $hasActiveCode = $activePayout && $resident->withdrawal_approval_expires_at?->isFuture()
            && ($resident->withdrawal_approval['transaction_id'] ?? null) === $activePayout->id;
        $encryptedCode = $request->session()->get('withdrawal_code');
        $code = $hasActiveCode && is_string($encryptedCode) ? Crypt::decryptString($encryptedCode) : null;

        return view('warga.pencairan', [
            'resident' => $resident,
            'activePayout' => $activePayout,
            'hasActiveCode' => $hasActiveCode,
            'pickupCode' => $hasActiveCode && is_string($code) && hash_equals($resident->withdrawal_approval['code_hash'], hash('sha256', $code)) ? $code : null,
            'withdrawals' => $resident->transactions()->where('type', 'withdrawal')
                ->when($activePayout, fn (Builder $query): Builder => $query->whereKeyNot($activePayout->id))
                ->latest()->orderByDesc('id')->paginate(10),
            'tenant' => $tenant,
            'remainingToday' => $limits->remainingToday($tenant, $resident),
        ]);
    }

    public function requestWithdrawal(Request $request, CashWithdrawalAction $action): RedirectResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'current_pin' => ['required', 'digits:4'],
            'channel' => ['nullable', 'in:tunai,transfer_bank'],
            'provider' => ['prohibited'],
            'account_number' => ['prohibited'],
            'account_holder' => ['prohibited'],
        ], [
            'channel.in' => 'Pilih pencairan tunai atau transfer ke rekening terverifikasi.',
        ]);
        $channel = $validated['channel'] ?? 'tunai';

        $action->request($this->getResident($request), (int) $validated['amount'], $validated['current_pin'], $channel);

        return back()->with('success', $channel === 'transfer_bank'
            ? 'Pengajuan transfer dikirim. Tunggu persetujuan pengurus.'
            : 'Pengajuan tunai dikirim. Tunggu persetujuan pengurus.');
    }

    public function updatePayoutAccount(UpdatePayoutAccountRequest $request, PayoutAccountAction $action): RedirectResponse
    {
        $action->submit(
            $this->getResident($request),
            $request->safe()->only(['payout_bank', 'payout_account_number', 'payout_account_holder']),
            $request->validated('current_pin'),
        );

        return back()->with('success', 'Rekening dikirim. Bawa kartu identitas dan buku tabungan ke petugas RT untuk verifikasi.');
    }

    public function withdrawalProof(Request $request, string $id): StreamedResponse
    {
        return DisbursementService::proofResponse(
            $this->getResident($request)->transactions()->where('type', 'withdrawal')->findOrFail($id),
        );
    }

    public function schedules(Request $request, CollectionCalendar $calendar): View
    {
        $resident = $this->getResident($request);

        return view('warga.jadwal', [
            'resident' => $resident,
            'calendar' => $calendar->month(Tenant::findOrFail($resident->tenant_id), $request->query('bulan')),
            'schedules' => CollectionSchedule::forTenant($resident->tenant_id)->upcoming()->with('officer:id,full_name')->get(),
        ]);
    }

    public function notifications(Request $request): View
    {
        $resident = $this->getResident($request);
        $notifications = $resident->notifications()->latest()->paginate(15);
        $unreadCount = $resident->unreadNotifications()->count();
        // Hanya notifikasi yang benar-benar tampil di halaman ini yang ditandai
        // terbaca, agar warga tidak kehilangan jejak notifikasi di halaman lain.
        $resident->unreadNotifications()->whereIn('id', $notifications->pluck('id'))->update(['read_at' => now()]);

        return view('warga.pemberitahuan', ['resident' => $resident, 'notifications' => $notifications, 'unreadCount' => $unreadCount]);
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

    public function authorizeWithdrawal(AuthorizeWithdrawalRequest $request, PinLockout $pinLockout): RedirectResponse
    {
        $validated = $request->validated();
        $pinError = null;
        $code = DB::transaction(function () use ($validated, $request, $pinLockout, &$pinError): ?string {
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

            $payout = $resident->transactions()->pendingPayout()->where('payout_channel', 'tunai')->whereNotNull('payout_approved_at')->first();
            if (! $payout) {
                throw ValidationException::withMessages(['payout' => 'Kode ambil hanya tersedia setelah pengurus menyetujui pengajuan tunai.']);
            }

            $code = strtoupper(Str::random(12));
            $resident->forceFill(['withdrawal_approval' => [
                'transaction_id' => $payout->id,
                'code_hash' => hash('sha256', $code),
                'expires_at' => now()->addMinutes(10)->toIso8601String(),
            ]])->save();

            AuditLog::create([
                'actor_id' => $resident->id,
                'tenant_id' => $resident->tenant_id,
                'actor_name' => $resident->full_name,
                'action' => 'AUTHORIZE_WITHDRAWAL',
                'target_type' => 'transaction',
                'target_id' => $payout->id,
                'details' => 'Warga membuat kode ambil tunai.',
                'ip_address' => $request->ip(),
            ]);

            return $code;
        });

        if ($code === null) {
            throw ValidationException::withMessages(['current_pin' => $pinError]);
        }

        return back()->with('withdrawal_code', Crypt::encryptString($code));
    }

    public function setoran(Request $request): View
    {
        $resident = $this->getResident($request);
        $allCategories = WasteCategory::forTenant($resident->tenant_id)->orderBy('name')
            ->get(['id', 'name', 'unit', 'price_per_unit', 'is_active', 'acceptance_criteria', 'preparation_guide']);
        $depositRequests = DepositRequest::where('resident_id', $resident->id)
            ->with(['transaction:id,total_amount', 'schedule.officer:id,full_name'])
            ->latest()->orderByDesc('id')->take(10)->get();

        return view('warga.setoran', [
            'resident' => $resident,
            'categories' => $allCategories->where('is_active', true)->values(),
            'categoriesById' => $allCategories->keyBy('id'),
            'schedules' => CollectionSchedule::forTenant($resident->tenant_id)->upcoming()->with('officer:id,full_name')->get(),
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
            'collection_schedule_id' => ['nullable', 'uuid'],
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
            'collection_schedule_id.uuid' => SubmitDepositRequestAction::SCHEDULE_UNAVAILABLE_MESSAGE,
        ]);

        $action->execute($this->getResident($request), $validated['items'], $validated['notes'] ?? null, $validated['collection_schedule_id'] ?? null);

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

            if ($resident->transactions()->activePayout()->exists()) {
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
                'new_pin' => ['required', 'digits:4', 'confirmed', new StrongPin],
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
