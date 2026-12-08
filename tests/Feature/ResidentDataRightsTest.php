<?php

namespace Tests\Feature;

use App\Actions\AnonymizeResidentAction;
use App\Actions\RecordDepositAction;
use App\Actions\RecordWithdrawalAction;
use App\Actions\ResolveWithdrawalAction;
use App\Models\AuditLog;
use App\Models\DepositRequest;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\WasteCategory;
use Database\Factories\ProfileFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ResidentDataRightsTest extends TestCase
{
    private const NAME = 'Ibu Rahma Lestari';

    private const PHONE = '081377788899';

    private const HOUSE = 'Blok K No. 7';

    public function test_resident_downloads_a_json_copy_of_only_their_own_data(): void
    {
        $resident = $this->resident();
        $neighbour = $this->resident(['phone_number' => '081377700011']);
        $category = WasteCategory::where('tenant_id', $resident->tenant_id)->firstOrFail();
        $officer = Profile::where('role', 'officer')->firstOrFail();
        app(RecordDepositAction::class)->execute($resident->id, $officer->id, [['category_id' => $category->id, 'weight' => 2]], 'Kardus kering');
        app(RecordDepositAction::class)->execute($neighbour->id, $officer->id, [['category_id' => $category->id, 'weight' => 1]], 'Milik tetangga');
        DepositRequest::create([
            'tenant_id' => $resident->tenant_id, 'resident_id' => $resident->id, 'status' => DepositRequest::STATUS_PENDING,
            'items' => [['category_id' => $category->id, 'weight' => 3.5]], 'notes' => 'Ambil hari Sabtu',
        ]);

        $response = $this->actingAs($resident)->withSession(['resident_id' => $resident->id])->get('/warga/profil/unduh-data');

        $response->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('profil.nama_lengkap', self::NAME)
            ->assertJsonPath('profil.nomor_whatsapp', self::PHONE)
            ->assertJsonPath('profil.saldo', $category->price_per_unit * 2)
            ->assertJsonCount(1, 'transaksi')
            ->assertJsonPath('transaksi.0.jenis', 'setoran')
            ->assertJsonPath('transaksi.0.catatan', 'Kardus kering')
            ->assertJsonPath('transaksi.0.rincian.0.komoditas', $category->name)
            ->assertJsonPath('pengajuan_setoran.0.status', 'Menunggu Timbang')
            ->assertJsonPath('pengajuan_setoran.0.perkiraan_sampah.0.komoditas', $category->name);
        $this->assertStringStartsWith('attachment; filename="data-saya-', $response->headers->get('Content-Disposition'));
        $this->assertStringNotContainsString('Milik tetangga', $response->getContent());
        $this->assertStringNotContainsString($resident->pin_hash, $response->getContent());
        $this->assertDatabaseHas('audit_logs', ['action' => 'RESIDENT_EXPORT_DATA', 'actor_id' => $resident->id]);
    }

    public function test_guest_is_redirected_to_resident_login_when_downloading_data(): void
    {
        $this->get('/warga/profil/unduh-data')->assertRedirect(route('warga.login'));
    }

    public function test_admin_anonymizes_a_closed_account_and_keeps_the_transaction_amounts(): void
    {
        $resident = $this->resident();
        $admin = Profile::where('role', 'admin')->firstOrFail();
        $category = WasteCategory::where('tenant_id', $resident->tenant_id)->firstOrFail();
        $deposit = app(RecordDepositAction::class)->execute($resident->id, $admin->id, [['category_id' => $category->id, 'weight' => 2]], 'Timbangan dari '.self::HOUSE);
        $code = $this->approveWithdrawal($resident->refresh(), $deposit['total_amount']);
        $withdrawal = app(RecordWithdrawalAction::class)->execute($resident->id, $admin->id, $deposit['total_amount'], $code, 'admin123456', 'Disalurkan kepada '.self::NAME, (string) Str::uuid());
        app(ResolveWithdrawalAction::class)->execute($admin, $withdrawal['transaction_id'], Transaction::PAYOUT_PAID);
        $rejected = DepositRequest::create([
            'tenant_id' => $resident->tenant_id,
            'resident_id' => $resident->id,
            'items' => [['category_id' => $category->id, 'weight' => 2]],
            'status' => DepositRequest::STATUS_REJECTED,
            'rejection_reason' => 'Hubungi '.self::PHONE,
        ]);

        $this->actingAs($resident)->withSession(['resident_id' => $resident->id]);
        $this->post('/warga/setoran', ['items' => [['category_id' => $category->id, 'weight' => 1]], 'notes' => 'Ambil di '.self::HOUSE])->assertSessionHasNoErrors();
        $this->delete('/warga/profil', ['current_pin' => ProfileFactory::PIN, 'confirm_deactivation' => '1'])->assertRedirect(route('warga.login'));

        $this->actingAs($admin)->from('/admin/warga')
            ->post("/admin/warga/{$resident->id}/anonimkan", ['admin_password' => 'admin123456'])
            ->assertRedirect('/admin/warga')
            ->assertSessionHas('success');

        $resident->refresh();
        $this->assertSame('Warga Terhapus #'.strtoupper(substr($resident->id, 0, 8)), $resident->full_name);
        $this->assertSame('anonim-'.$resident->id, $resident->phone_number);
        $this->assertNotNull($resident->anonymized_at);
        $this->assertSame([$deposit['total_amount'], $deposit['total_amount']], $resident->transactions()->orderBy('type')->pluck('total_amount')->all());
        $this->assertNull($rejected->fresh()->rejection_reason);
        $this->assertNull(Transaction::findOrFail($deposit['transaction_id'])->receiptData()['notes']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'ANONYMIZE_RESIDENT', 'actor_id' => $admin->id, 'target_id' => $resident->id]);

        $storedRecords = DB::table('profiles')->where('id', $resident->id)->get()->toJson()
            .DB::table('transactions')->where('resident_id', $resident->id)->get()->toJson()
            .DB::table('deposit_requests')->where('resident_id', $resident->id)->get()->toJson()
            .DB::table('audit_logs')->get()->toJson();
        foreach (['Rahma', '81377788899', 'Blok K'] as $identifier) {
            $this->assertStringNotContainsString($identifier, $storedRecords);
        }

        $this->post('/logout');
        $this->post('/daftar', ['full_name' => self::NAME, 'phone_number' => self::PHONE, 'house_number' => self::HOUSE, 'pin' => '2468', 'pin_confirmation' => '2468'])
            ->assertRedirect(route('login'));
        $this->assertTrue(Profile::where('phone_number', self::PHONE)->sole()->isAwaitingApproval());
    }

    public function test_data_migration_cleans_previously_anonymized_transaction_records(): void
    {
        $resident = $this->resident(state: 'deactivated');
        $resident->forceFill(['anonymized_at' => now(), 'full_name' => 'Alias Warga'])->save();
        $transaction = $resident->transactions()->create([
            'type' => 'deposit',
            'total_amount' => 1000,
            'notes' => self::HOUSE,
            'receipt_snapshot' => ['residentName' => self::NAME, 'residentPhone' => self::PHONE, 'notes' => self::HOUSE, 'totalAmount' => 1000],
        ]);

        $migration = require database_path('migrations/2026_11_29_125138_redact_closed_resident_records.php');
        $migration->up();
        $receipt = $transaction->fresh()->receiptData();

        $this->assertSame('Alias Warga', $receipt['residentName']);
        $this->assertSame('', $receipt['residentPhone']);
        $this->assertNull($receipt['notes']);
        $this->assertSame(1000, $receipt['totalAmount']);
        $this->assertDatabaseHas('transactions', ['id' => $transaction->id, 'total_amount' => 1000, 'notes' => null]);
    }

    public function test_wrong_admin_password_leaves_the_resident_data_unchanged(): void
    {
        $resident = $this->resident(state: 'deactivated');

        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())
            ->post("/admin/warga/{$resident->id}/anonimkan", ['admin_password' => 'salah-sekali'])
            ->assertSessionHasErrors(['admin_password' => 'Kata sandi pengurus tidak sesuai. Data warga tidak diubah.']);

        $this->assertSame(self::NAME, $resident->refresh()->full_name);
        $this->assertNull($resident->anonymized_at);
    }

    public function test_closed_account_that_still_holds_a_balance_is_not_anonymized(): void
    {
        $resident = $this->resident(['balance' => 5000], 'deactivated');

        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())
            ->post("/admin/warga/{$resident->id}/anonimkan", ['admin_password' => 'admin123456'])
            ->assertSessionHasErrors(['anonymize' => 'Akun ini masih memiliki saldo atau pencairan yang belum selesai.']);

        $this->assertSame(self::NAME, $resident->refresh()->full_name);
    }

    public function test_active_resident_cannot_be_anonymized(): void
    {
        $resident = $this->resident();

        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())
            ->post("/admin/warga/{$resident->id}/anonimkan", ['admin_password' => 'admin123456'])
            ->assertNotFound();

        $this->assertSame(self::NAME, $resident->refresh()->full_name);
    }

    public function test_officer_cannot_anonymize_a_resident(): void
    {
        $resident = $this->resident(state: 'deactivated');

        $this->actingAs(Profile::where('role', 'officer')->firstOrFail())
            ->post("/admin/warga/{$resident->id}/anonimkan", ['admin_password' => 'petugas123456'])
            ->assertForbidden();

        $this->assertSame(self::NAME, $resident->refresh()->full_name);
    }

    public function test_anonymized_account_is_no_longer_offered_for_reactivation(): void
    {
        $resident = $this->resident(state: 'deactivated');
        $admin = Profile::where('role', 'admin')->firstOrFail();
        app(AnonymizeResidentAction::class)->execute($admin, $resident->id, 'admin123456');

        $this->actingAs($admin)->get('/admin/warga')
            ->assertOk()
            ->assertViewHas('deactivatedResidents', fn ($deactivated): bool => $deactivated->isEmpty());
        $this->post("/admin/warga/{$resident->id}/aktifkan")->assertNotFound();
        $this->assertNotNull($resident->refresh()->deactivated_at);
        $this->assertSame(0, AuditLog::where('action', 'REACTIVATE_RESIDENT')->count());
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function resident(array $attributes = [], ?string $state = null): Profile
    {
        $factory = Profile::factory();

        return ($state ? $factory->{$state}() : $factory)->create($attributes + [
            'tenant_id' => Tenant::where('code', 'bs-rt05-rw08')->value('id'),
            'full_name' => self::NAME,
            'phone_number' => self::PHONE,
            'house_number' => self::HOUSE,
            'rt' => '05',
            'rw' => '08',
        ]);
    }
}
