<?php

namespace App\Http\Controllers;

use App\Actions\AnonymizeResidentAction;
use App\Actions\IssueWithdrawalKeyAction;
use App\Actions\PayoutAccountAction;
use App\Actions\RecordWithdrawalAction;
use App\Actions\ResolveWithdrawalAction;
use App\Http\Requests\IssueWithdrawalKeyRequest;
use App\Http\Requests\VerifyPayoutAccountRequest;
use App\Http\Requests\WithdrawBalanceRequest;
use App\Models\AuditLog;
use App\Models\DepositRequest;
use App\Models\Profile;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ResidentController extends Controller
{
    /**
     * Saat pengurus mengatur ulang PIN warga, kunci pencairan ikut dibatalkan agar pencairan berikutnya
     * kembali memerlukan petugas untuk memverifikasi warga dan menerbitkan kunci baru.
     */
    private const REVOKED_WITHDRAWAL_KEY = ['withdrawal_key_hash' => null, 'withdrawal_key_issued_at' => null];

    /**
     * Kategori alasan penghapusan warga dari daftar nasabah aktif.
     */
    private const REMOVAL_REASONS = [
        'moved_out' => 'Sudah tidak tinggal di sini / pindah domisili',
        'duplicate' => 'Data ganda / salah input',
        'resident_request' => 'Permintaan pengunduran diri warga',
        'other' => 'Alasan lainnya',
    ];

    public function index(Request $request)
    {
        $request->validate(['q' => ['nullable', 'string', 'max:255']]);
        $query = Profile::forTenant(auth()->user()->tenant_id)->where('role', 'resident')->active();

        if ($request->filled('q')) {
            $q = $request->q;
            $cleanQ = preg_replace('/\D/', '', $q);

            $query->where(function ($sub) use ($q, $cleanQ) {
                $sub->whereLike('full_name', $this->containsPattern($q))
                    ->orWhereLike('house_number', $this->containsPattern($q))
                    ->orWhereLike('phone_number', $this->containsPattern($q));

                if ($cleanQ !== '') {
                    $variations = Profile::getPhoneVariations($cleanQ);
                    $sub->orWhereIn('phone_number', $variations);
                }
            });
        }

        $residents = $query->orderBy('full_name')->paginate(15)->withQueryString();
        $pendingPayoutCount = auth()->user()->isAdmin()
            ? Transaction::forTenant(auth()->user()->tenant_id)->pendingPayout()->count()
            : 0;

        $pendingRegistrations = Profile::forTenant(auth()->user()->tenant_id)->where('role', 'resident')->awaitingApproval()
            ->oldest('registration_requested_at')->orderBy('id')->paginate(10, pageName: 'registration_page')->withQueryString();

        $deactivatedResidents = auth()->user()->isAdmin()
            ? Profile::forTenant(auth()->user()->tenant_id)->where('role', 'resident')->deactivated()->whereNull('anonymized_at')
                ->latest('deactivated_at')->orderBy('id')->paginate(10, pageName: 'deactivated_page')->withQueryString()
            : null;

        $removalReasons = self::REMOVAL_REASONS;

        $pendingPayoutAccounts = auth()->user()->role === 'officer'
            ? Profile::forTenant(auth()->user()->tenant_id)->where('role', 'resident')->active()
                ->whereNotNull('payout_account_submitted_at')->whereNull('payout_account_verified_at')
                ->oldest('payout_account_submitted_at')->orderBy('id')->paginate(10, pageName: 'payout_account_page')->withQueryString()
            : null;

        return view('admin.warga', compact('residents', 'pendingPayoutCount', 'pendingRegistrations', 'deactivatedResidents', 'removalReasons', 'pendingPayoutAccounts'));
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        return DB::transaction(function () use ($request): RedirectResponse|JsonResponse {
            $cleanPhone = Profile::normalizePhoneNumber($request->input('phone_number', ''));
            $request->merge(['phone_number' => $cleanPhone]);

            $request->validate([
                'full_name' => 'required|string|max:255',
                'phone_number' => ['required', 'string', 'regex:'.Profile::PHONE_PATTERN, 'unique:profiles,phone_number'],
                'rt' => 'required|string|max:10',
                'rw' => 'required|string|max:10',
                'house_number' => 'required|string|max:50',
                'savings_type' => 'nullable|string|in:regular,eid,charity',
            ], ['phone_number.regex' => Profile::PHONE_PATTERN_MESSAGE]);

            $tenantId = auth()->user()->tenant_id;

            $resident = Profile::create([
                'id' => Str::uuid(),
                'tenant_id' => $tenantId,
                'full_name' => $request->full_name,
                'phone_number' => $cleanPhone,
                'rt' => $request->rt,
                'rw' => $request->rw,
                'house_number' => $request->house_number,
                'role' => 'resident',
                'savings_type' => $request->input('savings_type', 'regular'),
                'balance' => 0,
            ]);
            $resident->forceFill(['registered_by' => auth()->id()])->save();

            $activationUrl = route('register', ['token' => $resident->issueActivationToken()]);

            AuditLog::create([
                'id' => Str::uuid(),
                'actor_id' => auth()->id(),
                'tenant_id' => auth()->user()->tenant_id,
                'actor_name' => auth()->user()->full_name,
                'action' => 'CREATE_RESIDENT',
                'target_type' => 'profile',
                'target_id' => $resident->id,
                'details' => "Pendaftaran nasabah baru: {$resident->full_name} ({$resident->household_code})",
                'ip_address' => $request->ip(),
            ]);

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => "Warga {$resident->full_name} berhasil didaftarkan.",
                    'data' => $resident,
                    'activation_url' => $activationUrl,
                ]);
            }

            return back()->with('success', "Warga {$resident->full_name} berhasil didaftarkan sebagai nasabah.")->with('activation_url', $activationUrl);
        });
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        return DB::transaction(function () use ($request, $id): RedirectResponse {
            $resident = Profile::forTenant(auth()->user()->tenant_id)->where('id', $id)->where('role', 'resident')->active()->lockForUpdate()->firstOrFail();

            $cleanPhone = Profile::normalizePhoneNumber($request->input('phone_number', ''));
            $request->merge(['phone_number' => $cleanPhone]);

            $validated = $request->validate([
                'full_name' => 'required|string|max:255',
                'phone_number' => ['required', 'string', 'regex:'.Profile::PHONE_PATTERN, 'unique:profiles,phone_number,'.$resident->id],
                'rt' => 'required|string|max:10',
                'rw' => 'required|string|max:10',
                'house_number' => 'required|string|max:50',
                'savings_type' => 'nullable|string|in:regular,eid,charity',
            ], ['phone_number.regex' => Profile::PHONE_PATTERN_MESSAGE]);

            $oldName = $resident->full_name;
            $resident->update($validated);

            AuditLog::create([
                'id' => Str::uuid(),
                'actor_id' => auth()->id(),
                'tenant_id' => auth()->user()->tenant_id,
                'actor_name' => auth()->user()->full_name,
                'action' => 'UPDATE_RESIDENT',
                'target_type' => 'profile',
                'target_id' => $resident->id,
                'details' => "Memperbarui profil warga {$oldName} -> {$resident->full_name}",
                'ip_address' => $request->ip(),
            ]);

            return back()->with('success', "Data warga {$resident->full_name} berhasil diperbarui.");
        });
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $validated = $request->validate([
            'reason_category' => ['required', 'string', Rule::in(array_keys(self::REMOVAL_REASONS))],
            'reason_note' => ['nullable', 'string', 'max:255'],
        ], [
            'reason_category.required' => 'Pilih kategori penghapusan warga.',
            'reason_category.in' => 'Pilih kategori penghapusan yang tersedia.',
            'reason_note.max' => 'Catatan alasan maksimal 255 karakter.',
        ]);

        return DB::transaction(function () use ($request, $validated, $id): RedirectResponse {
            $resident = Profile::forTenant($request->user()->tenant_id)
                ->where('role', 'resident')
                ->active()
                ->lockForUpdate()
                ->findOrFail($id);

            if ((int) $resident->balance !== 0 || $resident->transactions()->pendingPayout()->exists()) {
                return back()->with('error', "Nasabah {$resident->full_name} masih memiliki saldo Rp ".number_format((int) $resident->balance, 0, ',', '.').' atau pencairan tertahan. Selesaikan pencairan terlebih dahulu sebelum menghapus.');
            }

            $reasonLabel = self::REMOVAL_REASONS[$validated['reason_category']];
            $note = filled($validated['reason_note'] ?? null) ? ' · Catatan: '.trim((string) $validated['reason_note']) : '';
            $residentName = $resident->full_name;
            $householdCode = $resident->household_code;
            $hasHistory = $resident->transactions()->exists() || DepositRequest::where('resident_id', $resident->id)->exists();

            if ($hasHistory) {
                DepositRequest::where('resident_id', $resident->id)
                    ->pending()
                    ->update(['status' => DepositRequest::STATUS_CANCELLED]);

                $resident->forceFill([
                    'deactivated_at' => now(),
                    'pin_hash' => null,
                    'remember_token' => null,
                    'activation_token_hash' => null,
                    'activation_expires_at' => null,
                    'session_version' => (string) Str::uuid(),
                ] + self::REVOKED_WITHDRAWAL_KEY)->save();

                AuditLog::create([
                    'id' => Str::uuid(),
                    'actor_id' => $request->user()->id,
                    'tenant_id' => $resident->tenant_id,
                    'actor_name' => $request->user()->full_name,
                    'action' => 'DEACTIVATE_RESIDENT',
                    'target_type' => 'profile',
                    'target_id' => $resident->id,
                    'details' => "Menonaktifkan & menghapus warga dari daftar aktif: {$residentName} ({$householdCode}) · Kategori: {$reasonLabel}{$note}",
                    'ip_address' => $request->ip(),
                ]);

                return back()->with('success', "Warga {$residentName} memiliki riwayat transaksi sehingga dinonaktifkan dan dihapus dari daftar aktif ({$reasonLabel}).");
            }

            $resident->delete();

            AuditLog::create([
                'id' => Str::uuid(),
                'actor_id' => $request->user()->id,
                'tenant_id' => $request->user()->tenant_id,
                'actor_name' => $request->user()->full_name,
                'action' => 'DELETE_RESIDENT',
                'target_type' => 'profile',
                'target_id' => $id,
                'details' => "Menghapus data warga {$residentName} ({$householdCode}) · Kategori: {$reasonLabel}{$note}",
                'ip_address' => $request->ip(),
            ]);

            return back()->with('success', "Data warga {$residentName} berhasil dihapus ({$reasonLabel}).");
        });
    }

    public function resetPin(Request $request, string $id): RedirectResponse
    {
        return DB::transaction(function () use ($request, $id): RedirectResponse {
            $resident = Profile::forTenant(auth()->user()->tenant_id)->where('id', $id)->where('role', 'resident')->active()->lockForUpdate()->firstOrFail();
            $resident->forceFill(['pin_hash' => null] + self::REVOKED_WITHDRAWAL_KEY)->save();

            AuditLog::create([
                'id' => Str::uuid(),
                'actor_id' => auth()->id(),
                'tenant_id' => auth()->user()->tenant_id,
                'actor_name' => auth()->user()->full_name,
                'action' => 'RESET_RESIDENT_PIN',
                'target_type' => 'profile',
                'target_id' => $resident->id,
                'details' => "Reset PIN warga {$resident->full_name} oleh admin. Undangan aktivasi baru diterbitkan dan kunci pencairan dibatalkan.",
                'ip_address' => $request->ip(),
            ]);

            return back()->with('success', "PIN nasabah {$resident->full_name} di-reset dan kunci pencairannya dibatalkan. Bagikan undangan aktivasi agar warga membuat PIN baru sendiri, lalu minta petugas menerbitkan kunci baru.")
                ->with('activation_url', route('register', ['token' => $resident->issueActivationToken()]));
        });
    }

    public function invite(string $id): RedirectResponse
    {
        return DB::transaction(function () use ($id): RedirectResponse {
            $resident = Profile::forTenant(auth()->user()->tenant_id)->where('role', 'resident')->active()->lockForUpdate()->findOrFail($id);
            if ($resident->pin_hash) {
                return back()->with('error', 'PIN sudah aktif. Gunakan reset PIN jika diperlukan.');
            }

            $token = $resident->issueActivationToken();
            AuditLog::create([
                'actor_id' => auth()->id(), 'tenant_id' => $resident->tenant_id,
                'actor_name' => auth()->user()->full_name, 'action' => 'RESIDENT_INVITED',
                'target_type' => 'profile', 'target_id' => $resident->id,
                'details' => 'Pengurus menerbitkan ulang undangan aktivasi nasabah.',
                'ip_address' => request()->ip(),
            ]);

            return back()->with('success', 'Undangan berlaku dua hari dan hanya dapat digunakan sekali.')
                ->with('activation_url', route('register', ['token' => $token]));
        });
    }

    public function reactivate(Request $request, string $id): RedirectResponse
    {
        return DB::transaction(function () use ($request, $id): RedirectResponse {
            $resident = Profile::forTenant(auth()->user()->tenant_id)->where('role', 'resident')->deactivated()->whereNull('anonymized_at')->lockForUpdate()->findOrFail($id);
            $resident->forceFill(['deactivated_at' => null, 'pin_hash' => null] + self::REVOKED_WITHDRAWAL_KEY)->save();
            $token = $resident->issueActivationToken();

            AuditLog::create([
                'actor_id' => auth()->id(),
                'tenant_id' => $resident->tenant_id,
                'actor_name' => auth()->user()->full_name,
                'action' => 'REACTIVATE_RESIDENT',
                'target_type' => 'profile',
                'target_id' => $resident->id,
                'details' => "Mengaktifkan kembali akun nasabah {$resident->full_name} ({$resident->household_code}). PIN lama dan kunci pencairan dihapus, undangan aktivasi baru diterbitkan.",
                'ip_address' => $request->ip(),
            ]);

            return back()->with('success', "Akun {$resident->full_name} aktif kembali. Bagikan undangan agar warga membuat PIN baru, lalu minta petugas menerbitkan kunci pencairan baru.")
                ->with('activation_url', route('register', ['token' => $token]));
        });
    }

    public function anonymize(Request $request, AnonymizeResidentAction $action, string $id): RedirectResponse
    {
        $validated = $request->validate(['admin_password' => ['required', 'string', 'max:255']]);
        $resident = $action->execute($request->user(), $id, $validated['admin_password']);

        return back()->with('success', "Data pribadi warga dianonimkan. Riwayat transaksinya tetap tercatat sebagai {$resident->full_name}.");
    }

    public function issueWithdrawalKey(IssueWithdrawalKeyRequest $request, IssueWithdrawalKeyAction $action, string $id): RedirectResponse
    {
        ['resident' => $resident, 'key' => $key] = $action->execute($id, $request->user());

        return back()->with('issued_withdrawal_key', ['resident_name' => $resident->full_name, 'key' => $key]);
    }

    public function verifyPayoutAccount(VerifyPayoutAccountRequest $request, PayoutAccountAction $action, string $id): RedirectResponse
    {
        $resident = $action->verify($request->user(), $id);

        return back()->with('success', "Rekening {$resident->maskedPayoutAccount()} milik {$resident->full_name} terverifikasi.");
    }

    public function rejectPayoutAccount(Request $request, PayoutAccountAction $action, string $id): RedirectResponse
    {
        $resident = $action->reject($request->user(), $id);

        return back()->with('success', "Rekening {$resident->full_name} ditolak. Warga diminta mengajukan ulang.");
    }

    public function approveRegistration(Request $request, string $id): RedirectResponse
    {
        return DB::transaction(function () use ($request, $id): RedirectResponse {
            $resident = $this->findPendingRegistration($id);
            $resident->forceFill(['registration_requested_at' => null])->save();

            AuditLog::create([
                'actor_id' => auth()->id(),
                'tenant_id' => $resident->tenant_id,
                'actor_name' => auth()->user()->full_name,
                'action' => 'APPROVE_RESIDENT_REGISTRATION',
                'target_type' => 'profile',
                'target_id' => $resident->id,
                'details' => "Menyetujui pendaftaran mandiri {$resident->full_name} ({$resident->household_code})",
                'ip_address' => $request->ip(),
            ]);

            return back()->with('success', "Pendaftaran {$resident->full_name} disetujui. Warga sudah bisa masuk dengan nomor WhatsApp dan PIN-nya.");
        });
    }

    public function rejectRegistration(Request $request, string $id): RedirectResponse
    {
        return DB::transaction(function () use ($request, $id): RedirectResponse {
            $resident = $this->findPendingRegistration($id);
            AuditLog::forTenant($resident->tenant_id)->where('actor_id', $resident->id)
                ->update(['actor_name' => 'Pendaftar', 'ip_address' => null, 'details' => 'Pendaftaran mandiri ditolak.']);
            $resident->delete();

            AuditLog::create([
                'actor_id' => auth()->id(),
                'tenant_id' => $resident->tenant_id,
                'actor_name' => auth()->user()->full_name,
                'action' => 'REJECT_RESIDENT_REGISTRATION',
                'target_type' => 'profile',
                'target_id' => $resident->id,
                'details' => 'Menolak pendaftaran mandiri dan menghapus profil pendaftar.',
                'ip_address' => $request->ip(),
            ]);

            return back()->with('success', 'Pendaftaran ditolak dan profil pendaftar dihapus.');
        });
    }

    private function findPendingRegistration(string $id): Profile
    {
        return Profile::forTenant(auth()->user()->tenant_id)->where('role', 'resident')->awaitingApproval()->lockForUpdate()->findOrFail($id);
    }

    public function history(string $id)
    {
        $resident = Profile::forTenant(auth()->user()->tenant_id)->where('id', $id)->where('role', 'resident')->firstOrFail();
        $transactions = $resident->transactions()->posted()
            ->with(['items.category', 'officer'])
            ->orderByPostedAt()
            ->take(30)
            ->get();

        return response()->json([
            'success' => true,
            'resident' => [
                'id' => $resident->id,
                'full_name' => $resident->full_name,
                'phone_number' => $resident->phone_number,
                'household_code' => $resident->household_code,
                'balance' => $resident->balance,
                'has_pin' => ! empty($resident->pin_hash),
            ],
            'transactions' => $transactions->map(fn (Transaction $transaction): array => $transaction->toArray() + [
                'whatsapp_url' => $transaction->setRelation('resident', $resident)->receiptData()['whatsappUrl'] ?? '',
                'channel_label' => $transaction->type === 'withdrawal' ? $transaction->withdrawalChannelLabel() : null,
                'reversal_label' => $transaction->reversal_of_id ? $transaction->reversalLabel() : null,
                'increases_balance' => $transaction->increasesBalance(),
            ]),
        ]);
    }

    public function withdraw(WithdrawBalanceRequest $request, RecordWithdrawalAction $action)
    {
        $validated = $request->validated();

        try {
            $result = $action->execute(
                $validated['resident_id'],
                auth()->id(),
                $validated['amount'],
                $validated['authorization_code'],
                $validated['admin_password'],
                $validated['notes'] ?? null,
                $validated['request_id']
            );

            $request->session()->forget(['success', 'info']);
            $message = $result['replayed']
                ? 'Permintaan '.$result['transaction_id'].' sudah diproses sebelumnya. Periksa statusnya sebelum menyalurkan dana.'
                : 'Saldo Rp '.number_format($result['withdrawn_amount'], 0, ',', '.').' ditahan. Konfirmasi setelah dana disalurkan.';

            return redirect()->route('admin.withdrawals.index')->with($result['replayed'] ? 'info' : 'success', $message);
        } catch (UniqueConstraintViolationException $exception) {
            return back()->with('error', 'Identitas transaksi sudah digunakan. Muat ulang formulir.');
        } catch (ModelNotFoundException|\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function resolveWithdrawal(Request $request, ResolveWithdrawalAction $action, string $id): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:paid,cancelled'],
            'reason' => ['required_if:status,cancelled', 'nullable', 'string', 'max:255'],
            'authorization_code' => ['nullable', 'string', 'size:12', 'alpha_num:ascii'],
            'payout_proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:2048'],
            'payout_reference' => ['nullable', 'string', 'max:100'],
        ], [
            'reason.required_if' => 'Tulis alasan pembatalan agar warga tahu penyebabnya.',
            'reason.max' => 'Alasan pembatalan maksimal 255 karakter.',
            'payout_proof.file' => 'Bukti transfer gagal diunggah. Coba pilih berkasnya lagi.',
            'payout_proof.uploaded' => 'Bukti transfer gagal diunggah. Pastikan ukurannya tidak lebih dari 2 MB.',
            'payout_proof.mimes' => 'Bukti transfer harus berupa foto JPG/PNG atau berkas PDF.',
            'payout_proof.max' => 'Ukuran bukti transfer maksimal 2 MB.',
            'payout_reference.max' => 'Nomor referensi transfer maksimal 100 karakter.',
        ]);
        $transaction = $action->execute(
            $request->user(), $id, $validated['status'], $validated['reason'] ?? null, $validated['authorization_code'] ?? null,
            $request->file('payout_proof'), $validated['payout_reference'] ?? null,
        );

        $sendsWhatsApp = ! $transaction->isCashPayout() && $transaction->payout_proof_path !== null && filled(config('services.fonnte.token'));

        return $transaction->payout_status === Transaction::PAYOUT_PAID
            ? back()->with('success', 'Penyaluran dana terkonfirmasi.'.($sendsWhatsApp ? ' Bukti transfer dikirim otomatis ke WhatsApp warga.' : ''))
                ->with('withdrawal_receipt', $transaction->receiptData())
            : back()->with('success', 'Pencairan dibatalkan. Saldo warga dikembalikan.');
    }
}
