<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Profile;
use App\Models\Transaction;
use App\Services\DisbursementService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\TestCase;

class DisbursementTest extends TestCase
{
    public function test_resident_can_authorize_bank_transfer_withdrawal_and_admin_can_disburse(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['balance' => 50000]);
        $this->issueWithdrawalKey($resident);

        $this->actingAs($resident)->withSession(['resident_id' => $resident->id]);

        $response = $this->post('/warga/profil/persetujuan-penarikan', [
            'amount' => 20000,
            'current_pin' => '1234',
            'withdrawal_key' => self::WITHDRAWAL_KEY,
            'channel' => 'transfer_bank',
            'provider' => 'BCA',
            'account_number' => '603987210432',
            'account_holder' => 'Budi Santoso',
        ]);

        $response->assertSessionHas('withdrawal_code')
            ->assertSessionHas('withdrawal_amount', 20000)
            ->assertSessionHas('withdrawal_channel_label', 'Transfer Rekening Bank');

        $code = session('withdrawal_code');
        $approval = $resident->fresh()->withdrawal_approval;

        $this->assertSame(20000, $approval['amount']);
        $this->assertSame('transfer_bank', $approval['channel']);
        $this->assertSame('Transfer BCA (603987210432) a.n Budi Santoso', $approval['channel_label']);
        $this->assertStringNotContainsString('603987210432', $resident->fresh()->getRawOriginal('withdrawal_approval'));

        // Check the withdrawal page contains the generated code and method
        $this->get('/warga/pencairan')
            ->assertOk()
            ->assertSee($code)
            ->assertSee('Transfer Rekening Bank')
            ->assertDontSee('603987210432')
            ->assertSee('Rp 20.000');

        // Admin processes withdrawal
        $admin = Profile::where('role', 'admin')->firstOrFail();
        $this->actingAs($admin);

        $withdrawResponse = $this->post('/admin/warga/tarik', [
            'request_id' => (string) Str::uuid(),
            'resident_id' => $resident->id,
            'amount' => 20000,
            'authorization_code' => $code,
            'admin_password' => 'admin123456',
            'notes' => 'Pencairan saldo via transfer bank',
        ]);

        $withdrawResponse->assertSessionHas('success')->assertSessionMissing('withdrawal_receipt');
        $transaction = Transaction::sole();
        $resolveUrl = route('admin.withdrawals.resolve', $transaction->id);
        $this->assertSame(Transaction::PAYOUT_PENDING, $transaction->payout_status);
        $this->assertStringNotContainsString('603987210432', $transaction->getRawOriginal('payout_destination'));
        $this->get('/admin/pencairan')->assertOk()->assertSee('603987210432')->assertDontSee('Bukti Pencairan');
        $this->getJson(route('admin.transactions.show', $transaction->id))->assertNotFound();
        $this->get('/admin/laporan?type=withdrawal')->assertOk()->assertViewHas('totalWithdrawal', 0);
        $this->assertStringNotContainsString('PENCAIRAN_TRANSFER_BANK', $this->get('/admin/laporan/export-ledger?type=withdrawal')->streamedContent());

        $officer = Profile::where('role', 'officer')->firstOrFail();
        $this->actingAs($officer)->get('/admin/warga')->assertOk()->assertDontSee('603987210432');
        $this->actingAs($admin)->get('/admin/audit-log')->assertOk()->assertDontSee('603987210432');
        $this->actingAs($officer);
        $this->post($resolveUrl, ['status' => 'paid'])->assertForbidden();

        $this->actingAs($admin)->from(route('admin.withdrawals.index'))->post($resolveUrl, ['status' => 'paid'])
            ->assertSessionHas('withdrawal_receipt.id', $transaction->id);

        $receipt = session('withdrawal_receipt');
        $this->assertSame('Transfer Rekening Bank', $receipt['channelLabel']);
        $this->assertNotEmpty($receipt['whatsappUrl']);
        $this->assertStringContainsString('https://wa.me/', $receipt['whatsappUrl']);
        $this->assertStringNotContainsString('603987210432', $receipt['whatsappUrl']);

        // Admin view displays the WhatsApp proof button and channel label
        $this->get('/admin/pencairan')
            ->assertOk()
            ->assertSee('Bukti Pencairan')
            ->assertSee('Transfer Rekening Bank')
            ->assertDontSee('603987210432')
            ->assertSee('Kirim Bukti via WhatsApp');

        $this->post($resolveUrl, ['status' => 'paid'])->assertSessionHas('withdrawal_receipt.id', $transaction->id);
        $this->assertSame(1, AuditLog::where('action', 'CONFIRM_WITHDRAWAL')->count());
        $this->post($resolveUrl, ['status' => 'cancelled', 'reason' => 'Dana gagal ditransfer'])->assertSessionHasErrors('payout');
        $this->assertSame(Transaction::PAYOUT_PAID, $transaction->fresh()->payout_status);
        $this->assertNull($transaction->fresh()->payout_destination);
        $csv = $this->get('/admin/laporan/export-ledger?type=withdrawal')->assertOk()->streamedContent();
        $this->assertStringContainsString('PENCAIRAN_TRANSFER_BANK', $csv);
        $this->assertStringNotContainsString('PENCAIRAN_TUNAI', $csv);
        $this->assertSame(30000, (int) $resident->fresh()->balance);
    }

    public function test_cancelling_payout_restores_held_balance_once_without_creating_receipt(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['balance' => 5000]);
        $code = $this->approveWithdrawal($resident, 1500);
        $admin = Profile::where('role', 'admin')->firstOrFail();
        $this->actingAs($admin)->post('/admin/warga/tarik', [
            'request_id' => (string) Str::uuid(),
            'resident_id' => $resident->id,
            'amount' => 1500,
            'authorization_code' => $code,
            'admin_password' => 'admin123456',
        ])->assertSessionHas('success');
        $this->assertSame(3500, (int) $resident->fresh()->balance);

        $transaction = Transaction::sole();
        $url = route('admin.withdrawals.resolve', $transaction);
        $this->post($url, ['status' => 'cancelled', 'reason' => 'Warga tidak datang'])->assertSessionHas('success');
        $this->post($url, ['status' => 'cancelled', 'reason' => 'Warga tidak datang'])->assertSessionHas('success');
        $this->post($url, ['status' => 'paid'])->assertSessionHasErrors('payout');

        $this->assertSame(5000, (int) $resident->fresh()->balance);
        $this->assertSame(Transaction::PAYOUT_CANCELLED, $transaction->fresh()->payout_status);
        $this->assertNull($transaction->fresh()->receipt_snapshot);
        $this->assertSame(1, AuditLog::where('action', 'CANCEL_WITHDRAWAL')->count());
        $this->getJson(route('admin.transactions.show', $transaction))->assertNotFound();
    }

    public function test_cash_report_uses_the_jakarta_day_funds_were_disbursed(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-15 23:59:00', 'Asia/Jakarta')->utc());
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['balance' => 5000]);
        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())->post('/admin/warga/tarik', [
            'request_id' => (string) Str::uuid(),
            'resident_id' => $resident->id,
            'amount' => 1500,
            'authorization_code' => $this->approveWithdrawal($resident, 1500),
            'admin_password' => 'admin123456',
        ])->assertSessionHas('success');
        $transaction = Transaction::sole();

        $this->travel(2)->minutes();
        $this->post(route('admin.withdrawals.resolve', $transaction), ['status' => 'paid'])->assertSessionHas('success');
        $csv = $this->get('/admin/laporan/export-ledger?period=today&type=withdrawal')->assertOk()->streamedContent();
        $this->assertStringContainsString('2026-11-16 00:01:00', $csv);
        $this->assertStringContainsString('PENCAIRAN_TUNAI', $csv);
    }

    public function test_officer_audit_view_redacts_existing_payout_details(): void
    {
        $officer = Profile::where('role', 'officer')->firstOrFail();
        AuditLog::create([
            'tenant_id' => $officer->tenant_id,
            'actor_id' => $officer->id,
            'actor_name' => 'Pengurus uji',
            'action' => 'RECORD_WITHDRAWAL',
            'target_type' => 'transaction',
            'target_id' => (string) Str::uuid(),
            'details' => 'Pencairan saldo [Transfer BCA (603987210432) a.n Warga] Rp 5.000 (Sisa saldo: Rp 10.000)',
        ]);

        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())->get('/admin/audit-log')
            ->assertOk()->assertSee('Pencairan saldo Rp 5.000')->assertDontSee('603987210432');
        $this->get('/admin/audit-log?q=603987210432')->assertOk()->assertDontSee('Pengurus uji');
    }

    public function test_resident_can_authorize_ewallet_withdrawal(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['balance' => 50000]);
        $this->issueWithdrawalKey($resident);

        $this->actingAs($resident)->withSession(['resident_id' => $resident->id]);

        $this->post('/warga/profil/persetujuan-penarikan', [
            'amount' => 15000,
            'current_pin' => '1234',
            'withdrawal_key' => self::WITHDRAWAL_KEY,
            'channel' => 'ewallet',
            'provider' => 'GoPay',
            'account_number' => '081234567890',
            'account_holder' => 'Budi Santoso',
        ])->assertSessionHas('withdrawal_channel_label', 'Dompet Digital (E-Wallet)');

        $approval = $resident->fresh()->withdrawal_approval;
        $this->assertSame('ewallet', $approval['channel']);
        $this->assertSame('GoPay (081234567890) a.n Budi Santoso', $approval['channel_label']);
    }

    public function test_validation_requires_provider_and_account_for_non_cash_channels(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['balance' => 50000]);

        $this->actingAs($resident)->withSession(['resident_id' => $resident->id]);

        $this->post('/warga/profil/persetujuan-penarikan', [
            'amount' => 15000,
            'current_pin' => '1234',
            'withdrawal_key' => self::WITHDRAWAL_KEY,
            'channel' => 'transfer_bank',
        ])->assertSessionHasErrors(['provider', 'account_number', 'account_holder']);

        $this->post('/warga/profil/persetujuan-penarikan', [
            'amount' => 15000,
            'current_pin' => '1234',
            'withdrawal_key' => self::WITHDRAWAL_KEY,
            'channel' => 'ewallet',
        ])->assertSessionHasErrors(['provider', 'account_number', 'account_holder']);
    }

    public function test_disbursement_service_whatsapp_formatting(): void
    {
        $receipt = [
            'id' => '12345678-abcd-ef01-2345-6789abcdef01',
            'residentName' => 'Siti Aminah',
            'totalAmount' => 75000,
            'newBalance' => 25000,
            'channelLabel' => 'Transfer BCA (1234567890) a.n Siti Aminah',
            'date' => '06 November 2026, 19:30',
            'officerName' => 'Pak Budi RT',
            'type' => 'withdrawal',
        ];

        $url = DisbursementService::generateWhatsAppUrl('081234567890', $receipt);

        $this->assertStringStartsWith('https://wa.me/6281234567890?text=', $url);
        $this->assertStringContainsString('Siti%20Aminah', $url);
        $this->assertStringContainsString('75.000', $url);
        $this->assertStringContainsString('Transfer%20BCA', $url);
    }

    public function test_admin_can_type_the_resident_approval_code_in_lowercase(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['balance' => 50000]);
        $code = $this->approveWithdrawal($resident, 20000);

        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())->post('/admin/warga/tarik', [
            'request_id' => (string) Str::uuid(),
            'resident_id' => $resident->id,
            'amount' => 20000,
            'authorization_code' => strtolower($code),
            'admin_password' => 'admin123456',
        ])->assertSessionHas('success', 'Saldo Rp 20.000 ditahan. Konfirmasi setelah dana disalurkan.');

        $this->assertSame(30000, $resident->fresh()->balance);
        $this->assertSame(Transaction::PAYOUT_PENDING, Transaction::sole()->payout_status);
    }
}
