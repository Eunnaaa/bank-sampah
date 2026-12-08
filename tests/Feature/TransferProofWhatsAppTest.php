<?php

namespace Tests\Feature;

use App\Jobs\SendTransferProofWhatsApp;
use App\Models\CashEntry;
use App\Models\Profile;
use App\Models\Transaction;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TransferProofWhatsAppTest extends TestCase
{
    public function test_marking_a_transfer_paid_sends_the_proof_to_the_residents_whatsapp(): void
    {
        $this->enableFonnte();
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true, 'detail' => 'success! message in queue'])]);
        $payout = $this->approvedTransfer();

        $this->markTransferred($payout)
            ->assertSessionHas('success', 'Penyaluran dana terkonfirmasi. Bukti transfer dikirim otomatis ke WhatsApp warga.');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.fonnte.com/send'
            && $request->hasHeader('Authorization', 'token-uji')
            && $request->hasFile('file')
            && $this->field($request, 'target') === '081999888777'
            && str_contains($this->field($request, 'message'), '*Rekening Tujuan:* Transfer BCA (••••0432) a.n Budi Santoso')
            && str_contains($this->field($request, 'message'), '*No. Referensi:* TRF-01'));
        $this->assertNotNull($payout->fresh()->payout_whatsapp_sent_at);
        $this->get(route('admin.withdrawals.index'))->assertOk()->assertSee('Terkirim ke WhatsApp');
    }

    public function test_rejected_delivery_is_shown_and_the_admin_can_resend_it(): void
    {
        $this->enableFonnte();
        Http::fake(['api.fonnte.com/*' => Http::sequence()
            ->push(['status' => false, 'reason' => 'device disconnected'])
            ->push(['status' => true, 'detail' => 'success! message in queue'])]);
        $payout = $this->approvedTransfer();
        $this->markTransferred($payout);

        $this->assertSame('Fonnte menolak pengiriman: device disconnected.', $payout->fresh()->payout_whatsapp_error);
        $this->get(route('admin.withdrawals.index'))->assertOk()->assertSee('Gagal kirim WhatsApp: Fonnte menolak pengiriman: device disconnected.');

        $this->post(route('admin.withdrawals.whatsapp', $payout))
            ->assertSessionHas('success', 'Bukti transfer sedang dikirim ulang ke WhatsApp warga.');

        $payout->refresh();
        $this->assertNotNull($payout->payout_whatsapp_sent_at);
        $this->assertNull($payout->payout_whatsapp_error);
        Http::assertSentCount(2);
        $this->assertDatabaseHas('audit_logs', ['action' => 'RESEND_TRANSFER_PROOF_WHATSAPP', 'target_id' => $payout->id]);
    }

    public function test_unreachable_gateway_is_recorded_without_undoing_the_payout(): void
    {
        $this->enableFonnte();
        Http::fake(['api.fonnte.com/*' => Http::failedConnection()]);
        $payout = $this->approvedTransfer();

        $this->markTransferred($payout)->assertSessionHasNoErrors();

        $payout->refresh();
        $this->assertSame(Transaction::PAYOUT_PAID, $payout->payout_status);
        $this->assertSame(SendTransferProofWhatsApp::UNREACHABLE_MESSAGE, $payout->payout_whatsapp_error);
    }

    public function test_nothing_is_sent_while_the_fonnte_token_is_empty(): void
    {
        Storage::fake('local');
        config(['services.fonnte.token' => null]);
        Http::fake();
        $payout = $this->approvedTransfer();

        $this->markTransferred($payout)->assertSessionHas('success', 'Penyaluran dana terkonfirmasi.');
        $this->post(route('admin.withdrawals.whatsapp', $payout))
            ->assertSessionHas('error', 'Token Fonnte belum diisi di .env, jadi bukti transfer belum bisa dikirim ke WhatsApp.');

        Http::assertNothingSent();
        $this->assertNull($payout->fresh()->payout_whatsapp_sent_at);
    }

    public function test_cash_payouts_are_never_sent_as_transfer_proof(): void
    {
        $this->enableFonnte();
        Http::fake();
        $resident = $this->resident();
        $payout = $this->approvedCashWithdrawal($resident, 5000);
        $payout->update(['payout_status' => Transaction::PAYOUT_PAID, 'payout_paid_at' => now(), 'payout_proof_path' => 'bukti-transfer/tunai.jpg']);

        (new SendTransferProofWhatsApp($payout->id))->handle();

        Http::assertNothingSent();
    }

    public function test_only_the_rts_admin_can_resend_a_transfer_proof(): void
    {
        $this->enableFonnte();
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true])]);
        $payout = $this->approvedTransfer();
        $this->markTransferred($payout);

        $this->actingAs(Profile::where('role', 'officer')->firstOrFail())->post(route('admin.withdrawals.whatsapp', $payout))->assertForbidden();
        $this->actingAs(Profile::factory()->admin()->create())->post(route('admin.withdrawals.whatsapp', $payout))->assertNotFound();

        Http::assertSentCount(1);
    }

    private function enableFonnte(): void
    {
        Storage::fake('local');
        config(['services.fonnte.token' => 'token-uji', 'services.fonnte.url' => 'https://api.fonnte.com/send']);
    }

    private function resident(): Profile
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['balance' => 12000]);
        $resident->forceFill([
            'payout_bank' => 'BCA', 'payout_account_number' => '603987210432', 'payout_account_holder' => 'Budi Santoso',
            'payout_account_submitted_at' => now(), 'payout_account_verified_at' => now(),
        ])->save();

        return $resident;
    }

    private function approvedTransfer(): Transaction
    {
        $resident = $this->resident();
        $admin = Profile::where('role', 'admin')->firstOrFail();
        CashEntry::create([
            'tenant_id' => $admin->tenant_id, 'recorded_by' => $admin->id, 'direction' => CashEntry::INCOME,
            'category' => 'modal', 'amount' => 9000, 'entry_date' => today(config('app.business_timezone')),
        ]);
        $resident->decrement('balance', 5000);

        return $resident->transactions()->create([
            'type' => 'withdrawal', 'total_amount' => 5000, 'balance_after' => $resident->balance,
            'payout_status' => Transaction::PAYOUT_PENDING, 'payout_channel' => 'transfer_bank',
            'payout_destination' => 'Transfer BCA (603987210432) a.n Budi Santoso',
            'payout_approved_at' => now(), 'resident_approved_at' => now(),
        ]);
    }

    private function markTransferred(Transaction $payout): TestResponse
    {
        return $this->actingAs(Profile::where('role', 'admin')->firstOrFail())->post(route('admin.withdrawals.resolve', $payout), [
            'status' => 'paid', 'payout_proof' => UploadedFile::fake()->image('bukti.jpg'), 'payout_reference' => 'TRF-01',
        ]);
    }

    private function field(Request $request, string $name): ?string
    {
        return collect($request->data())->firstWhere('name', $name)['contents'] ?? null;
    }
}
