<?php

namespace App\Http\Controllers;

use App\Actions\CashWithdrawalAction;
use App\Actions\ReverseWithdrawalAction;
use App\Jobs\SendTransferProofWhatsApp;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Services\CashBookService;
use App\Services\DisbursementService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WithdrawalController extends Controller
{
    public function index(Request $request, CashBookService $cashBook): View
    {
        $validated = $request->validate([
            'status' => ['nullable', 'in:all,paid,cancelled,rejected'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $tenantId = $request->user()->tenant_id;
        $status = $validated['status'] ?? 'all';
        $search = trim($validated['q'] ?? '');

        $withdrawals = fn (): Builder => Transaction::forTenant($tenantId)->where('type', 'withdrawal')
            ->with(['resident:id,full_name,house_number,phone_number,payout_account_holder,payout_account_verified_by', 'resident.payoutAccountVerifier:id,full_name', 'officer:id,full_name', 'resolver:id,full_name'])->withExists('reversal');

        $pendingPayouts = $withdrawals()->pendingPayout()->orderByRaw('coalesce(payout_approved_at, created_at)')->orderBy('id')
            ->paginate(10, pageName: 'pending_page')->withQueryString();

        $history = $withdrawals()
            ->when($status === 'paid', fn (Builder $query): Builder => $query->posted())
            ->when(in_array($status, [Transaction::PAYOUT_CANCELLED, Transaction::PAYOUT_REJECTED], true), fn (Builder $query): Builder => $query->where('payout_status', $status))
            ->when($status === 'all', fn (Builder $query): Builder => $query->where(fn (Builder $resolved): Builder => $resolved
                ->whereNull('payout_status')->orWhereIn('payout_status', [Transaction::PAYOUT_PAID, Transaction::PAYOUT_CANCELLED, Transaction::PAYOUT_REJECTED])))
            ->when($search !== '', fn (Builder $query): Builder => $query->whereHas('resident', fn (Builder $resident): Builder => $resident->whereLike('full_name', $this->containsPattern($search))))
            ->latest()->orderByDesc('id')
            ->paginate(15)->withQueryString();

        return view('admin.pencairan', [
            'tenant' => Tenant::findOrFail($tenantId),
            'pendingPayouts' => $pendingPayouts,
            'requests' => $withdrawals()->where('payout_status', Transaction::PAYOUT_REQUESTED)->oldest()->orderBy('id')
                ->paginate(10, pageName: 'requests_page')->withQueryString(),
            'availableCash' => $cashBook->summary($tenantId)['available'],
            'history' => $history,
            'status' => $status,
            'search' => $search,
            'whatsappEnabled' => filled(config('services.fonnte.token')),
        ]);
    }

    public function decide(Request $request, CashWithdrawalAction $action, string $id): RedirectResponse
    {
        $validated = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'reason' => ['required_if:decision,reject', 'nullable', 'in:cash_unavailable,resident_request'],
        ]);
        $rejected = $validated['decision'] === 'reject';
        $payout = $action->decide($request->user(), $id, $rejected ? Transaction::PAYOUT_REASONS[$validated['reason']] : null);

        return back()->with('success', match (true) {
            $rejected => 'Pengajuan pencairan ditolak.',
            $payout->isCashPayout() => 'Saldo ditahan. Warga dapat mengambil uang tunai di Pos RT.',
            default => 'Saldo ditahan. Transfer dana ke rekening warga, lalu unggah bukti transfernya.',
        });
    }

    public function resendProofToWhatsApp(Request $request, string $id): RedirectResponse
    {
        if (blank(config('services.fonnte.token'))) {
            return back()->with('error', 'Token Fonnte belum diisi di .env, jadi bukti transfer belum bisa dikirim ke WhatsApp.');
        }

        DB::transaction(function () use ($request, $id): void {
            $payout = Transaction::forTenant($request->user()->tenant_id)->where('type', 'withdrawal')
                ->where('payout_status', Transaction::PAYOUT_PAID)->whereNotNull('payout_proof_path')
                ->lockForUpdate()->findOrFail($id);
            $payout->update(['payout_whatsapp_sent_at' => null, 'payout_whatsapp_error' => null]);

            AuditLog::create([
                'actor_id' => $request->user()->id,
                'tenant_id' => $request->user()->tenant_id,
                'actor_name' => $request->user()->full_name,
                'action' => 'RESEND_TRANSFER_PROOF_WHATSAPP',
                'target_type' => 'transaction',
                'target_id' => $payout->id,
                'details' => 'Pengurus mengirim ulang bukti transfer ke WhatsApp warga.',
                'ip_address' => $request->ip(),
            ]);

            SendTransferProofWhatsApp::dispatch($payout->id);
        });

        return back()->with('success', 'Bukti transfer sedang dikirim ulang ke WhatsApp warga.');
    }

    public function proof(Request $request, string $id): StreamedResponse
    {
        return DisbursementService::proofResponse(
            Transaction::forTenant($request->user()->tenant_id)->where('type', 'withdrawal')->findOrFail($id),
        );
    }

    public function reverse(Request $request, ReverseWithdrawalAction $action, string $id): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
            'admin_password' => ['required', 'string', 'max:255'],
        ], ['reason.required' => 'Tulis alasan koreksi pencairan.']);

        $action->execute($request->user(), $id, $validated['reason'], $validated['admin_password']);

        return back()->with('success', 'Koreksi pencairan tercatat. Saldo warga dikembalikan.');
    }

    public function updateLimits(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'withdrawal_min_amount' => ['nullable', 'integer', 'min:1', 'max:9999999999'],
            'withdrawal_daily_limit' => ['nullable', 'integer', 'min:1', 'max:9999999999', Rule::when($request->filled('withdrawal_min_amount'), 'gte:withdrawal_min_amount')],
            'withdrawal_transfer_min_amount' => ['nullable', 'integer', 'min:1', 'max:9999999999'],
            'eid_withdrawal_opens_on' => ['nullable', 'required_with:eid_withdrawal_closes_on', 'date_format:Y-m-d'],
            'eid_withdrawal_closes_on' => ['nullable', 'required_with:eid_withdrawal_opens_on', 'date_format:Y-m-d', 'after_or_equal:eid_withdrawal_opens_on'],
        ], [
            'eid_withdrawal_opens_on.required_with' => 'Isi tanggal mulai pencairan Tabungan Hari Raya.',
            'eid_withdrawal_closes_on.required_with' => 'Isi tanggal akhir pencairan Tabungan Hari Raya.',
            'eid_withdrawal_closes_on.after_or_equal' => 'Tanggal akhir tidak boleh sebelum tanggal mulai.',
            'withdrawal_min_amount.min' => 'Nominal minimum harus lebih dari Rp 0.',
            'withdrawal_daily_limit.min' => 'Batas harian harus lebih dari Rp 0.',
            'withdrawal_transfer_min_amount.min' => 'Nominal minimum transfer harus lebih dari Rp 0.',
            'withdrawal_daily_limit.gte' => 'Batas harian tidak boleh lebih kecil dari nominal minimum.',
        ]);

        DB::transaction(function () use ($request, $validated): void {
            $tenant = Tenant::query()->lockForUpdate()->findOrFail($request->user()->tenant_id);
            $tenant->update($validated);
            $describe = fn (?int $amount): string => $amount === null ? 'tanpa batas' : 'Rp '.number_format($amount, 0, ',', '.');

            AuditLog::create([
                'actor_id' => $request->user()->id,
                'tenant_id' => $tenant->id,
                'actor_name' => $request->user()->full_name,
                'action' => 'UPDATE_WITHDRAWAL_LIMITS',
                'target_type' => 'tenant',
                'target_id' => $tenant->id,
                'details' => 'Aturan pencairan: minimum '.$describe($tenant->withdrawal_min_amount).', minimum transfer '.$describe($tenant->withdrawal_transfer_min_amount)
                    .', batas harian per warga '.$describe($tenant->withdrawal_daily_limit)
                    .', Tabungan Hari Raya '.($tenant->eid_withdrawal_opens_on ? $tenant->eid_withdrawal_opens_on->toDateString().' s.d. '.$tenant->eid_withdrawal_closes_on->toDateString() : 'ditutup').'.',
                'ip_address' => $request->ip(),
            ]);
        });

        return back()->with('success', 'Aturan pencairan RT berhasil disimpan.');
    }
}
