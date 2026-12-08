<?php

namespace Tests\Feature;

use App\Actions\CashWithdrawalAction;
use App\Actions\PayoutAccountAction;
use App\Actions\ResolveWithdrawalAction;
use App\Models\CashEntry;
use App\Models\Profile;
use App\Models\Transaction;
use App\Services\CashBookService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BankTransferWithdrawalTest extends TestCase
{
    private const ACCOUNT = ['payout_bank' => 'BCA', 'payout_account_number' => '6039 8721-0432', 'payout_account_holder' => 'Budi Santoso'];

    private const DESTINATION = 'Transfer BCA (603987210432) a.n Budi Santoso';

    public function test_resident_submits_a_bank_account_that_waits_for_officer_verification(): void
    {
        $resident = $this->resident();
        $this->actingAs($resident)->withSession(['resident_id' => $resident->id]);

        $this->put(route('warga.payout-account.update'), self::ACCOUNT + ['current_pin' => '1234'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Rekening dikirim. Bawa kartu identitas dan buku tabungan ke petugas RT untuk verifikasi.');

        $resident->refresh();
        $this->assertSame('603987210432', $resident->payout_account_number);
        $this->assertStringNotContainsString('603987210432', $resident->getRawOriginal('payout_account_number'));
        $this->assertTrue($resident->isPayoutAccountAwaitingVerification());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'RESIDENT_SUBMIT_PAYOUT_ACCOUNT', 'target_id' => $resident->id,
            'details' => 'Warga mengajukan rekening transfer BCA ••••0432 a.n Budi Santoso untuk diverifikasi petugas.',
        ]);
        $this->get(route('warga.withdrawals.index'))->assertOk()
            ->assertSee('<select id="withdrawal-channel" name="channel"', false)
            ->assertSee('BCA ••••0432 a.n Budi Santoso')
            ->assertSee('Menunggu verifikasi.')
            ->assertDontSee('603987210432')
            ->assertDontSee('value="transfer_bank"', false);
    }

    public function test_wrong_pin_keeps_the_verified_bank_account(): void
    {
        $resident = $this->residentWithVerifiedAccount();
        $this->actingAs($resident)->withSession(['resident_id' => $resident->id]);

        $this->put(route('warga.payout-account.update'), ['payout_account_number' => '111122223333', 'current_pin' => '9999'] + self::ACCOUNT)
            ->assertSessionHasErrorsIn('payoutAccount', ['current_pin' => 'PIN saat ini tidak sesuai.']);

        $this->assertSame('603987210432', $resident->fresh()->payout_account_number);
        $this->assertTrue($resident->fresh()->hasVerifiedPayoutAccount());
    }

    public function test_account_number_must_contain_six_to_twenty_digits(): void
    {
        $resident = $this->resident();
        $this->actingAs($resident)->withSession(['resident_id' => $resident->id]);

        $this->put(route('warga.payout-account.update'), ['payout_account_number' => '12AB', 'current_pin' => '1234'] + self::ACCOUNT)
            ->assertSessionHasErrorsIn('payoutAccount', ['payout_account_number' => 'Nomor rekening harus 6 sampai 20 digit angka.']);

        $this->assertNull($resident->fresh()->payout_account_number);
    }

    public function test_officer_verifies_the_account_after_checking_identity_in_person(): void
    {
        $resident = $this->residentWithSubmittedAccount();
        $officer = $this->officer();
        $url = route('admin.residents.payout-account.verify', $resident);
        $this->actingAs($officer)->get(route('admin.residents.index'))->assertOk()
            ->assertSee('Rekening Menunggu Verifikasi')->assertSee('603987210432');

        $this->post($url, ['officer_password' => 'petugas123456'])
            ->assertSessionHasErrors(['identity_verified' => 'Pastikan identitas warga dan buku tabungannya sudah diperiksa secara langsung.']);
        $this->assertFalse($resident->fresh()->hasVerifiedPayoutAccount());
        $this->post($url, ['officer_password' => 'petugas123456', 'identity_verified' => '1'])
            ->assertSessionHas('success', 'Rekening BCA ••••0432 a.n Budi Santoso milik Keluarga Budi Santoso terverifikasi.');

        $resident->refresh();
        $this->assertTrue($resident->hasVerifiedPayoutAccount());
        $this->assertSame($officer->id, $resident->payout_account_verified_by);
        $this->assertSame(['Rekening transfer terverifikasi'], $resident->notifications()->get()->pluck('data.title')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'VERIFY_PAYOUT_ACCOUNT', 'actor_id' => $officer->id, 'target_id' => $resident->id]);
    }

    public function test_admin_cannot_verify_a_bank_account(): void
    {
        $resident = $this->residentWithSubmittedAccount();

        $this->actingAs($this->admin())->post(route('admin.residents.payout-account.verify', $resident), [
            'officer_password' => 'admin123456', 'identity_verified' => '1',
        ])->assertForbidden();

        $this->assertFalse($resident->fresh()->hasVerifiedPayoutAccount());
    }

    public function test_officer_cannot_verify_an_account_from_another_rt(): void
    {
        $outsider = Profile::factory()->create();
        $outsider->forceFill(['payout_bank' => 'BRI', 'payout_account_number' => '998877665544', 'payout_account_holder' => 'Warga Lain', 'payout_account_submitted_at' => now()])->save();

        $this->actingAs($this->officer())->post(route('admin.residents.payout-account.verify', $outsider), [
            'officer_password' => 'petugas123456', 'identity_verified' => '1',
        ])->assertNotFound();

        $this->assertFalse($outsider->fresh()->hasVerifiedPayoutAccount());
    }

    public function test_officer_rejects_an_account_that_does_not_match_the_resident(): void
    {
        $resident = $this->residentWithSubmittedAccount();

        $this->actingAs($this->officer())->post(route('admin.residents.payout-account.reject', $resident))
            ->assertSessionHas('success', 'Rekening Keluarga Budi Santoso ditolak. Warga diminta mengajukan ulang.');

        $resident->refresh();
        $this->assertNull($resident->payout_account_number);
        $this->assertNull($resident->payout_account_submitted_at);
        $this->assertSame(['Rekening transfer belum terverifikasi'], $resident->notifications()->get()->pluck('data.title')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'REJECT_PAYOUT_ACCOUNT', 'target_id' => $resident->id]);
    }

    public function test_transfer_request_needs_a_verified_account(): void
    {
        $resident = $this->residentWithSubmittedAccount();
        $this->actingAs($resident)->withSession(['resident_id' => $resident->id]);

        $this->post(route('warga.withdrawals.store'), ['amount' => 5000, 'current_pin' => '1234', 'channel' => 'transfer_bank'])
            ->assertSessionHasErrors(['channel' => CashWithdrawalAction::UNVERIFIED_ACCOUNT_MESSAGE]);

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_transfer_minimum_applies_even_to_the_whole_remaining_balance(): void
    {
        $resident = $this->residentWithVerifiedAccount(8000);
        $resident->tenant->update(['withdrawal_min_amount' => 9000, 'withdrawal_transfer_min_amount' => 10000]);
        $this->actingAs($resident)->withSession(['resident_id' => $resident->id]);

        $this->post(route('warga.withdrawals.store'), ['amount' => 8000, 'current_pin' => '1234', 'channel' => 'transfer_bank'])
            ->assertSessionHasErrors(['amount' => 'Pencairan lewat transfer minimal Rp 10.000. Nominal yang lebih kecil dapat dicairkan tunai di Pos RT.']);
        $this->assertDatabaseCount('transactions', 0);

        $this->post(route('warga.withdrawals.store'), ['amount' => 8000, 'current_pin' => '1234', 'channel' => 'tunai'])->assertSessionHasNoErrors();
        $this->assertSame('tunai', Transaction::sole()->payout_channel);
    }

    public function test_admin_sets_the_transfer_minimum(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('admin.withdrawals.limits'), ['withdrawal_transfer_min_amount' => 10000])
            ->assertSessionHas('success', 'Aturan pencairan RT berhasil disimpan.');

        $this->assertSame(10000, $admin->tenant->fresh()->withdrawal_transfer_min_amount);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'UPDATE_WITHDRAWAL_LIMITS',
            'details' => 'Aturan pencairan: minimum tanpa batas, minimum transfer Rp 10.000, batas harian per warga tanpa batas, Tabungan Hari Raya ditutup.',
        ]);
    }

    public function test_resident_receives_a_transfer_with_proof_after_admin_approval(): void
    {
        Storage::fake('local');
        $resident = $this->residentWithVerifiedAccount();
        $admin = $this->admin();
        $this->addCash($admin, 9000);
        $this->actingAs($resident)->withSession(['resident_id' => $resident->id]);

        $this->get(route('warga.withdrawals.index'))->assertOk()
            ->assertSee('<select id="withdrawal-channel" name="channel"', false)
            ->assertSeeInOrder(['value="tunai"', 'value="transfer_bank"'], false);

        $this->post(route('warga.withdrawals.store'), ['amount' => 5000, 'current_pin' => '1234', 'channel' => 'transfer_bank'])
            ->assertSessionHas('success', 'Pengajuan transfer dikirim. Tunggu persetujuan pengurus.');
        $payout = Transaction::sole();
        $this->assertSame('transfer_bank', $payout->payout_channel);
        $this->assertSame(self::DESTINATION, $payout->payout_destination);
        $this->assertStringNotContainsString('603987210432', $payout->getRawOriginal('payout_destination'));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'REQUEST_TRANSFER_WITHDRAWAL', 'target_id' => $payout->id,
            'details' => 'Warga mengajukan pencairan transfer ke BCA ••••0432 a.n Budi Santoso. Rp 5.000',
        ]);

        $this->actingAs($admin)->post(route('admin.withdrawals.decide', $payout), ['decision' => 'approve'])
            ->assertSessionHas('success', 'Saldo ditahan. Transfer dana ke rekening warga, lalu unggah bukti transfernya.');
        $this->assertSame(7000, (int) $resident->fresh()->balance);
        $this->get(route('admin.withdrawals.index'))->assertOk()->assertSee(self::DESTINATION)->assertSee('Tandai Sudah Ditransfer');

        $resolveUrl = route('admin.withdrawals.resolve', $payout);
        $this->post($resolveUrl, ['status' => 'paid'])->assertSessionHasErrors(['payout_proof' => ResolveWithdrawalAction::PROOF_REQUIRED_MESSAGE]);
        $this->post($resolveUrl, ['status' => 'paid', 'payout_proof' => UploadedFile::fake()->create('bukti.svg', 4, 'image/svg+xml')])
            ->assertSessionHasErrors(['payout_proof' => 'Bukti transfer harus berupa foto JPG/PNG atau berkas PDF.']);
        $this->post($resolveUrl, ['status' => 'paid', 'payout_proof' => UploadedFile::fake()->image('bukti.jpg'), 'payout_reference' => 'TRF-20261208-01'])
            ->assertSessionHas('withdrawal_receipt.id', $payout->id);

        $payout->refresh();
        $this->assertSame(Transaction::PAYOUT_PAID, $payout->payout_status);
        $this->assertNull($payout->payout_destination);
        $this->assertSame('TRF-20261208-01', $payout->payout_reference);
        $this->assertStringStartsWith("bukti-transfer/{$admin->tenant_id}/", $payout->payout_proof_path);
        Storage::disk('local')->assertExists($payout->payout_proof_path);
        $this->assertSame('Transfer BCA (••••0432) a.n Budi Santoso', $payout->receipt_snapshot['destinationLabel']);
        $this->assertSame(4000, app(CashBookService::class)->summary($admin->tenant_id)['cash']);
        $this->assertEqualsCanonicalizing(['Pencairan transfer disetujui', 'Pencairan disalurkan'], $resident->notifications()->get()->pluck('data.title')->all());

        $this->actingAs($resident)->withSession(['resident_id' => $resident->id]);
        $this->get(route('warga.withdrawals.index'))->assertOk()
            ->assertSee('Ke Transfer BCA (••••0432) a.n Budi Santoso')
            ->assertSee('No. referensi: TRF-20261208-01')
            ->assertSee(route('warga.withdrawals.proof', $payout))
            ->assertDontSee('603987210432');
        $this->get(route('warga.withdrawals.proof', $payout))->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_transfer_proof_is_visible_only_to_its_resident_and_the_rts_admin(): void
    {
        Storage::fake('local');
        $resident = $this->residentWithVerifiedAccount();
        $payout = $this->paidTransferWithProof($resident);
        $otherResident = Profile::factory()->create(['tenant_id' => $resident->tenant_id]);
        $otherAdmin = Profile::factory()->admin()->create();

        $this->get(route('warga.withdrawals.proof', $payout))->assertRedirect(route('warga.login'));
        $this->actingAs($otherResident)->withSession(['resident_id' => $otherResident->id])
            ->get(route('warga.withdrawals.proof', $payout))->assertNotFound();
        $this->actingAs($this->officer())->get(route('admin.withdrawals.proof', $payout))->assertForbidden();
        $this->actingAs($otherAdmin)->get(route('admin.withdrawals.proof', $payout))->assertNotFound();
        $this->actingAs($this->admin())->get(route('admin.withdrawals.proof', $payout))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_failed_resolution_does_not_keep_the_uploaded_proof(): void
    {
        Storage::fake('local');
        $resident = $this->residentWithVerifiedAccount();
        $payout = $this->approvedTransfer($resident, 5000);

        $this->actingAs($this->admin())->post(route('admin.withdrawals.resolve', $payout), [
            'status' => 'paid', 'payout_proof' => UploadedFile::fake()->image('bukti.jpg'),
        ])->assertSessionHasErrors(['payout' => 'Kas tunai saat ini belum cukup untuk menyerahkan dana.']);

        $this->assertSame(Transaction::PAYOUT_PENDING, $payout->fresh()->payout_status);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_anonymizing_a_resident_deletes_transfer_proofs_and_the_bank_account(): void
    {
        Storage::fake('local');
        $resident = $this->residentWithVerifiedAccount(0);
        $payout = $this->paidTransferWithProof($resident);
        $resident->forceFill(['deactivated_at' => now()])->save();

        $this->actingAs($this->admin())->post(route('admin.residents.anonymize', $resident), ['admin_password' => 'admin123456'])
            ->assertSessionHasNoErrors();

        Storage::disk('local')->assertMissing('bukti-transfer/lama.jpg');
        $payout->refresh();
        $this->assertNull($payout->payout_proof_path);
        $this->assertArrayNotHasKey('destinationLabel', $payout->receipt_snapshot);
        $this->assertNull($resident->fresh()->payout_account_number);
        $this->assertNull($resident->fresh()->payout_account_verified_at);
    }

    public function test_data_export_shows_only_the_masked_bank_account(): void
    {
        $resident = $this->residentWithVerifiedAccount();

        $response = $this->actingAs($resident)->withSession(['resident_id' => $resident->id])->get(route('warga.profil.export'));

        $response->assertOk()->assertJsonPath('profil.rekening_transfer.rekening', 'BCA ••••0432 a.n Budi Santoso')
            ->assertJsonPath('profil.rekening_transfer.status', 'terverifikasi');
        $this->assertStringNotContainsString('603987210432', $response->getContent());
    }

    public function test_officer_who_registered_the_resident_cannot_verify_their_account(): void
    {
        $officer = $this->officer();
        $resident = $this->residentWithSubmittedAccount();
        $resident->forceFill(['registered_by' => $officer->id])->save();

        $this->actingAs($officer)->post(route('admin.residents.payout-account.verify', $resident), [
            'officer_password' => 'petugas123456', 'identity_verified' => '1',
        ])->assertSessionHasErrors(['identity_verified' => PayoutAccountAction::SELF_REGISTERED_MESSAGE]);

        $this->assertFalse($resident->fresh()->hasVerifiedPayoutAccount());
    }

    public function test_approval_card_shows_the_verifier_and_warns_when_the_holder_name_differs(): void
    {
        $resident = $this->residentWithVerifiedAccount();
        $resident->forceFill(['payout_account_holder' => 'Orang Lain'])->save();
        $resident->transactions()->create([
            'type' => 'withdrawal', 'total_amount' => 5000, 'resident_approved_at' => now(),
            'payout_status' => Transaction::PAYOUT_REQUESTED, 'payout_channel' => 'transfer_bank',
            'payout_destination' => 'Transfer BCA (603987210432) a.n Orang Lain',
        ]);

        $this->actingAs($this->admin())->get(route('admin.withdrawals.index'))->assertOk()
            ->assertSee('Rekening diverifikasi oleh Pak RT Slamet.')
            ->assertSee('Nama pemilik rekening berbeda dengan nama warga Keluarga Budi Santoso.');
    }

    private function resident(int $balance = 12000): Profile
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['balance' => $balance]);

        return $resident;
    }

    private function residentWithSubmittedAccount(int $balance = 12000): Profile
    {
        $resident = $this->resident($balance);
        $resident->forceFill([
            'payout_bank' => 'BCA', 'payout_account_number' => '603987210432', 'payout_account_holder' => 'Budi Santoso',
            'payout_account_submitted_at' => now(),
        ])->save();

        return $resident;
    }

    private function residentWithVerifiedAccount(int $balance = 12000): Profile
    {
        $resident = $this->residentWithSubmittedAccount($balance);
        $resident->forceFill(['payout_account_verified_at' => now(), 'payout_account_verified_by' => $this->officer()->id])->save();

        return $resident;
    }

    private function approvedTransfer(Profile $resident, int $amount): Transaction
    {
        $resident->decrement('balance', $amount);

        return $resident->transactions()->create([
            'type' => 'withdrawal', 'total_amount' => $amount, 'balance_after' => $resident->balance,
            'payout_status' => Transaction::PAYOUT_PENDING, 'payout_channel' => 'transfer_bank', 'payout_destination' => self::DESTINATION,
            'payout_approved_at' => now(), 'resident_approved_at' => now(),
        ]);
    }

    private function paidTransferWithProof(Profile $resident): Transaction
    {
        Storage::disk('local')->put('bukti-transfer/lama.jpg', UploadedFile::fake()->image('lama.jpg')->getContent());

        return $resident->transactions()->create([
            'type' => 'withdrawal', 'total_amount' => 5000, 'balance_after' => $resident->balance,
            'payout_status' => Transaction::PAYOUT_PAID, 'payout_channel' => 'transfer_bank', 'payout_paid_at' => now(),
            'payout_approved_at' => now(), 'resident_approved_at' => now(), 'payout_proof_path' => 'bukti-transfer/lama.jpg',
            'receipt_snapshot' => ['id' => 'lama', 'type' => 'withdrawal', 'residentName' => $resident->full_name, 'destinationLabel' => 'Transfer BCA (••••0432) a.n Budi Santoso'],
        ]);
    }

    private function addCash(Profile $admin, int $amount): void
    {
        CashEntry::create([
            'tenant_id' => $admin->tenant_id, 'recorded_by' => $admin->id,
            'direction' => CashEntry::INCOME, 'category' => 'modal', 'amount' => $amount,
            'entry_date' => today(config('app.business_timezone')),
        ]);
    }

    private function officer(): Profile
    {
        return Profile::where('role', 'officer')->firstOrFail();
    }

    private function admin(): Profile
    {
        return Profile::where('role', 'admin')->firstOrFail();
    }
}
