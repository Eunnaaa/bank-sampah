<?php

namespace Tests\Feature;

use App\Actions\SubmitDepositRequestAction;
use App\Models\AuditLog;
use App\Models\CollectionSchedule;
use App\Models\DepositRequest;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\WasteCategory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DepositRequestTest extends TestCase
{
    public function test_guest_is_redirected_to_login_from_deposit_request_page(): void
    {
        $response = $this->get('/warga/setoran');

        $response->assertRedirect(route('warga.login'));
    }

    public function test_resident_submits_deposit_request_without_changing_balance(): void
    {
        $resident = $this->createResident(['balance' => 10000]);
        $category = $this->createCategory();

        $response = $this->withSession(['resident_id' => $resident->id])->post('/warga/setoran', [
            'items' => [['category_id' => strtoupper($category->id), 'weight' => '2.5']],
            'notes' => 'Kardus sudah dilipat',
        ]);

        $response->assertRedirect(route('warga.deposits.index'));
        $response->assertSessionHas('success', 'Pengajuan setoran terkirim. Bawa sampah Anda ke pos timbang. Saldo masuk setelah petugas menimbang dan menyetujuinya.');
        $depositRequest = DepositRequest::where('resident_id', $resident->id)->sole();
        $this->assertSame(DepositRequest::STATUS_PENDING, $depositRequest->status);
        $this->assertSame([['category_id' => $category->id, 'weight' => 2.5]], $depositRequest->items);
        $this->assertSame('Kardus sudah dilipat', $depositRequest->notes);
        $this->assertSame(10000, (int) $resident->refresh()->balance);
        $this->assertDatabaseMissing('transactions', ['resident_id' => $resident->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'RESIDENT_SUBMIT_DEPOSIT_REQUEST', 'target_id' => $depositRequest->id]);
    }

    public function test_resident_cannot_submit_second_request_while_one_is_pending(): void
    {
        $resident = $this->createResident();
        $category = $this->createCategory();
        $this->createPendingRequest($resident, $category);

        $response = $this->withSession(['resident_id' => $resident->id])->from('/warga/setoran')->post('/warga/setoran', [
            'items' => [['category_id' => $category->id, 'weight' => '1']],
        ]);

        $response->assertSessionHasErrors(['items' => SubmitDepositRequestAction::PENDING_EXISTS_MESSAGE]);
        $this->assertSame(1, DepositRequest::where('resident_id', $resident->id)->count());
    }

    public function test_submission_rejects_category_from_another_tenant(): void
    {
        $resident = $this->createResident();
        $otherTenant = Tenant::create(['code' => 'rt99', 'name' => 'RT 99', 'rt' => '99', 'rw' => '99']);
        $foreignCategory = $this->createCategory(['tenant_id' => $otherTenant->id]);

        $response = $this->withSession(['resident_id' => $resident->id])->from('/warga/setoran')->post('/warga/setoran', [
            'items' => [['category_id' => $foreignCategory->id, 'weight' => '1']],
        ]);

        $response->assertSessionHasErrors(['items' => 'Pilih jenis sampah yang masih aktif di katalog RT Anda.']);
        $this->assertDatabaseMissing('deposit_requests', ['resident_id' => $resident->id]);
    }

    public function test_submission_rejects_inactive_category(): void
    {
        $resident = $this->createResident();
        $inactiveCategory = $this->createCategory(['is_active' => false]);

        $response = $this->withSession(['resident_id' => $resident->id])->from('/warga/setoran')->post('/warga/setoran', [
            'items' => [['category_id' => $inactiveCategory->id, 'weight' => '1']],
        ]);

        $response->assertSessionHasErrors(['items' => 'Pilih jenis sampah yang masih aktif di katalog RT Anda.']);
        $this->assertDatabaseMissing('deposit_requests', ['resident_id' => $resident->id]);
    }

    public function test_empty_submission_asks_for_at_least_one_item(): void
    {
        $resident = $this->createResident();

        $response = $this->withSession(['resident_id' => $resident->id])->from('/warga/setoran')->post('/warga/setoran', []);

        $response->assertSessionHasErrors(['items' => 'Tambahkan minimal satu jenis sampah.']);
    }

    public function test_submission_rejects_the_same_category_twice(): void
    {
        $resident = $this->createResident();
        $category = $this->createCategory();

        $response = $this->withSession(['resident_id' => $resident->id])->from('/warga/setoran')->post('/warga/setoran', [
            'items' => [['category_id' => $category->id, 'weight' => '1'], ['category_id' => $category->id, 'weight' => '2']],
        ]);

        $response->assertSessionHasErrors(['items.0.category_id' => 'Jenis sampah yang sama cukup ditulis sekali.']);
        $this->assertDatabaseMissing('deposit_requests', ['resident_id' => $resident->id]);
    }

    public function test_deposit_form_shows_the_sorting_guide_of_each_commodity(): void
    {
        $resident = $this->createResident();
        $this->createCategory(['acceptance_criteria' => 'Kering dan tidak berminyak', 'preparation_guide' => 'Lipat rata dan ikat']);

        $response = $this->withSession(['resident_id' => $resident->id])->get('/warga/setoran');

        $response->assertOk()->assertSee('Diterima: Kering dan tidak berminyak', false)->assertSee('Cara menyiapkan: Lipat rata dan ikat', false);
    }

    public function test_deposit_page_shows_pending_request_with_cancel_action(): void
    {
        $resident = $this->createResident();
        $depositRequest = $this->createPendingRequest($resident, $this->createCategory());

        $response = $this->withSession(['resident_id' => $resident->id])->get('/warga/setoran');

        $response->assertOk();
        $response->assertSee('Menunggu Ditimbang');
        $response->assertSee('Kardus Uji · 2 kg');
        $response->assertSee(route('warga.deposits.cancel', $depositRequest->id));
    }

    public function test_resident_cancels_own_pending_request(): void
    {
        $resident = $this->createResident();
        $depositRequest = $this->createPendingRequest($resident, $this->createCategory());

        $response = $this->withSession(['resident_id' => $resident->id])->from('/warga/setoran')->delete(route('warga.deposits.cancel', $depositRequest->id));

        $response->assertSessionHas('success', 'Pengajuan setoran dibatalkan.');
        $this->assertSame(DepositRequest::STATUS_CANCELLED, $depositRequest->refresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'RESIDENT_CANCEL_DEPOSIT_REQUEST', 'target_id' => $depositRequest->id]);
    }

    public function test_resident_cannot_cancel_another_residents_request(): void
    {
        $owner = $this->createResident();
        $depositRequest = $this->createPendingRequest($owner, $this->createCategory());
        $otherResident = $this->createResident(['phone_number' => '081555444999']);

        $response = $this->withSession(['resident_id' => $otherResident->id])->delete(route('warga.deposits.cancel', $depositRequest->id));

        $response->assertNotFound();
        $this->assertSame(DepositRequest::STATUS_PENDING, $depositRequest->refresh()->status);
    }

    public function test_weighing_portal_lists_pending_requests_for_officer(): void
    {
        $resident = $this->createResident();
        $this->createPendingRequest($resident, $this->createCategory());

        $response = $this->actingAs($this->officer())->get('/admin/timbang');

        $response->assertOk();
        $response->assertSee('Antrean Pengajuan Setoran');
        $response->assertSee('Ibu Siti Aminah');
        $response->assertSee('Kardus Uji');
    }

    public function test_officer_approves_request_with_weighed_weight_and_credits_balance(): void
    {
        $resident = $this->createResident(['balance' => 1000]);
        $category = $this->createCategory();
        $depositRequest = $this->createPendingRequest($resident, $category);

        $response = $this->actingAs($this->officer())->postJson(route('admin.deposit-requests.approve', $depositRequest->id), [
            'request_id' => (string) Str::uuid(),
            'items' => [['category_id' => $category->id, 'weight' => 3.5]],
            'notes' => 'Ditimbang di pos',
        ]);

        $response->assertOk();
        $response->assertJsonPath('data.total_amount', 7000);
        $response->assertJsonPath('data.new_balance', 8000);
        $this->assertSame(8000, (int) $resident->refresh()->balance);
        $depositRequest->refresh();
        $this->assertSame(DepositRequest::STATUS_APPROVED, $depositRequest->status);
        $this->assertSame($this->officer()->id, $depositRequest->reviewed_by);
        $transaction = Transaction::findOrFail($depositRequest->transaction_id);
        $this->assertSame(7000, $transaction->total_amount);
        $this->assertSame('3.50', $transaction->items()->sole()->weight);
        $this->assertDatabaseHas('audit_logs', ['action' => 'APPROVE_DEPOSIT_REQUEST', 'target_id' => $depositRequest->id]);
    }

    public function test_approving_a_request_twice_credits_balance_once(): void
    {
        $resident = $this->createResident();
        $category = $this->createCategory();
        $depositRequest = $this->createPendingRequest($resident, $category);
        $payload = fn (): array => ['request_id' => (string) Str::uuid(), 'items' => [['category_id' => $category->id, 'weight' => 1]]];
        $this->actingAs($this->officer())->postJson(route('admin.deposit-requests.approve', $depositRequest->id), $payload())->assertOk();

        $response = $this->postJson(route('admin.deposit-requests.approve', $depositRequest->id), $payload());

        $response->assertUnprocessable();
        $response->assertJsonPath('message', 'Pengajuan setoran ini sudah diproses. Muat ulang halaman timbang.');
        $this->assertSame(2000, (int) $resident->refresh()->balance);
        $this->assertSame(1, Transaction::where('resident_id', $resident->id)->count());
    }

    public function test_retrying_the_same_approval_returns_the_original_receipt_without_adding_balance(): void
    {
        $resident = $this->createResident();
        $category = $this->createCategory();
        $depositRequest = $this->createPendingRequest($resident, $category);
        $url = route('admin.deposit-requests.approve', $depositRequest->id);
        $payload = ['request_id' => (string) Str::uuid(), 'items' => [['category_id' => $category->id, 'weight' => 1]]];

        $original = $this->actingAs($this->officer())->postJson($url, $payload)->assertOk();
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.receipt', $original->json('data.receipt'));
        $this->postJson($url, ['items' => [['category_id' => $category->id, 'weight' => 2]]] + $payload)
            ->assertUnprocessable();

        $this->assertSame(2000, (int) $resident->fresh()->balance);
        $this->assertSame(1, $resident->transactions()->count());
        $this->assertSame(1, AuditLog::where('action', 'APPROVE_DEPOSIT_REQUEST')->where('target_id', $depositRequest->id)->count());
    }

    public function test_approval_without_items_is_rejected_by_validation(): void
    {
        $depositRequest = $this->createPendingRequest($this->createResident(), $this->createCategory());

        $response = $this->actingAs($this->officer())->postJson(route('admin.deposit-requests.approve', $depositRequest->id), [
            'request_id' => (string) Str::uuid(),
            'items' => [],
        ]);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors('items');
        $this->assertSame(DepositRequest::STATUS_PENDING, $depositRequest->refresh()->status);
    }

    public function test_officer_cannot_approve_request_from_another_tenant(): void
    {
        $otherTenant = Tenant::create(['code' => 'rt99', 'name' => 'RT 99', 'rt' => '99', 'rw' => '99']);
        $resident = $this->createResident(['tenant_id' => $otherTenant->id]);
        $category = $this->createCategory(['tenant_id' => $otherTenant->id]);
        $depositRequest = $this->createPendingRequest($resident, $category);

        $response = $this->actingAs($this->officer())->postJson(route('admin.deposit-requests.approve', $depositRequest->id), [
            'request_id' => (string) Str::uuid(),
            'items' => [['category_id' => $category->id, 'weight' => 1]],
        ]);

        $response->assertUnprocessable();
        $response->assertJsonPath('message', 'Pengajuan atau nasabah tidak ditemukan atau sudah tidak aktif.');
        $this->assertSame(DepositRequest::STATUS_PENDING, $depositRequest->refresh()->status);
        $this->assertSame(0, (int) $resident->refresh()->balance);
    }

    public function test_resident_cannot_use_approval_endpoint(): void
    {
        $resident = $this->createResident();
        $category = $this->createCategory();
        $depositRequest = $this->createPendingRequest($resident, $category);

        $response = $this->actingAs($resident)->post(route('admin.deposit-requests.approve', $depositRequest->id), [
            'request_id' => (string) Str::uuid(),
            'items' => [['category_id' => $category->id, 'weight' => 100]],
        ]);

        $response->assertRedirect(route('warga.dashboard'));
        $this->assertSame(DepositRequest::STATUS_PENDING, $depositRequest->refresh()->status);
        $this->assertSame(0, (int) $resident->refresh()->balance);
    }

    public function test_officer_rejects_request_with_reason(): void
    {
        $resident = $this->createResident();
        $depositRequest = $this->createPendingRequest($resident, $this->createCategory());

        $response = $this->actingAs($this->officer())->from('/admin/timbang')->post(route('admin.deposit-requests.reject', $depositRequest->id), [
            'reason' => 'Sampah masih basah',
        ]);

        $response->assertRedirect('/admin/timbang');
        $response->assertSessionHas('success', 'Pengajuan setoran Ibu Siti Aminah ditolak.');
        $depositRequest->refresh();
        $this->assertSame(DepositRequest::STATUS_REJECTED, $depositRequest->status);
        $this->assertSame('Sampah masih basah', $depositRequest->rejection_reason);
        $this->assertSame($this->officer()->id, $depositRequest->reviewed_by);
        $this->assertDatabaseMissing('transactions', ['resident_id' => $resident->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'REJECT_DEPOSIT_REQUEST', 'target_id' => $depositRequest->id]);
    }

    public function test_rejection_requires_a_reason(): void
    {
        $depositRequest = $this->createPendingRequest($this->createResident(), $this->createCategory());

        $response = $this->actingAs($this->officer())->from('/admin/timbang')->post(route('admin.deposit-requests.reject', $depositRequest->id), []);

        $response->assertSessionHasErrors(['reason' => 'Tulis alasan penolakan agar warga tahu apa yang perlu diperbaiki.']);
        $this->assertSame(DepositRequest::STATUS_PENDING, $depositRequest->refresh()->status);
    }

    public function test_deactivating_account_cancels_pending_request(): void
    {
        $resident = $this->createResident();
        $depositRequest = $this->createPendingRequest($resident, $this->createCategory());

        $this->withSession(['resident_id' => $resident->id])->delete('/warga/profil', [
            'current_pin' => '4321',
            'confirm_deactivation' => '1',
        ])->assertRedirect(route('warga.login'));

        $this->assertSame(DepositRequest::STATUS_CANCELLED, $depositRequest->refresh()->status);
    }

    public function test_dashboard_announces_pending_deposit_requests(): void
    {
        $this->createPendingRequest($this->createResident(), $this->createCategory());

        $response = $this->actingAs($this->officer())->get('/admin');

        $response->assertOk();
        $response->assertSee('1 pengajuan setoran warga menunggu ditimbang.');
    }

    public function test_resident_submits_a_request_for_the_chosen_schedule_and_officer(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00', 'Asia/Jakarta'));
        $resident = $this->createResident();
        $category = $this->createCategory();
        $schedule = $this->createSchedule(['officer_id' => $this->officer()->id]);
        $label = 'Sabtu, 05 Desember 2026 · 08:00 sampai 11:00 WIB · Pos Timbang Melati · Petugas: Pak RT Slamet';
        $this->withSession(['resident_id' => $resident->id])->get('/warga/setoran')->assertOk()
            ->assertSee('<option value="'.$schedule->id.'"', false)
            ->assertSee($label);

        $response = $this->post('/warga/setoran', [
            'collection_schedule_id' => $schedule->id,
            'items' => [['category_id' => $category->id, 'weight' => '2']],
        ]);

        $response->assertRedirect(route('warga.deposits.index'));
        $depositRequest = DepositRequest::where('resident_id', $resident->id)->sole();
        $this->assertSame($schedule->id, $depositRequest->collection_schedule_id);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'RESIDENT_SUBMIT_DEPOSIT_REQUEST',
            'target_id' => $depositRequest->id,
            'details' => "Nasabah mengajukan setoran 1 jenis sampah untuk ditimbang petugas. Jadwal: {$label}.",
        ]);
        $this->get('/warga/setoran')->assertOk()->assertSee('Jadwal timbang:')->assertSee($label);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    #[DataProvider('unavailableSchedules')]
    public function test_submission_rejects_a_schedule_that_is_not_open(bool $ownTenant, array $attributes): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00', 'Asia/Jakarta'));
        $resident = $this->createResident();
        $schedule = $ownTenant ? $this->createSchedule($attributes) : CollectionSchedule::factory()->create();

        $response = $this->withSession(['resident_id' => $resident->id])->from('/warga/setoran')->post('/warga/setoran', [
            'collection_schedule_id' => $schedule->id,
            'items' => [['category_id' => $this->createCategory()->id, 'weight' => '1']],
        ]);

        $response->assertSessionHasErrors(['collection_schedule_id' => SubmitDepositRequestAction::SCHEDULE_UNAVAILABLE_MESSAGE]);
        $this->assertDatabaseMissing('deposit_requests', ['resident_id' => $resident->id]);
    }

    /**
     * @return array<string, array{bool, array<string, mixed>}>
     */
    public static function unavailableSchedules(): array
    {
        return [
            'another RT' => [false, []],
            'cancelled' => [true, ['status' => CollectionSchedule::STATUS_CANCELLED]],
            'already done' => [true, ['status' => CollectionSchedule::STATUS_DONE]],
            'past date' => [true, ['collection_date' => '2026-12-01']],
        ];
    }

    public function test_pending_request_warns_when_its_schedule_is_cancelled(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00', 'Asia/Jakarta'));
        $resident = $this->createResident();
        $depositRequest = $this->createPendingRequest($resident, $this->createCategory());
        $depositRequest->update(['collection_schedule_id' => $this->createSchedule(['status' => CollectionSchedule::STATUS_CANCELLED])->id]);

        $response = $this->withSession(['resident_id' => $resident->id])->get('/warga/setoran');

        $response->assertOk()->assertSee('Jadwal dibatalkan pengurus:')
            ->assertSee('Sabtu, 05 Desember 2026 · 08:00 sampai 11:00 WIB · Pos Timbang Melati · Petugas: Semua petugas');
    }

    public function test_weighing_queue_marks_requests_on_the_officers_own_schedule(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00', 'Asia/Jakarta'));
        $category = $this->createCategory();
        $own = $this->createPendingRequest($this->createResident(), $category);
        $own->update(['collection_schedule_id' => $this->createSchedule(['officer_id' => $this->officer()->id])->id]);
        $other = $this->createPendingRequest($this->createResident(['phone_number' => '081555444999', 'full_name' => 'Pak Joko']), $category);
        $other->update(['collection_schedule_id' => $this->createSchedule(['officer_id' => Profile::where('role', 'admin')->firstOrFail()->id, 'location' => 'Balai Warga'])->id]);

        $response = $this->actingAs($this->officer())->get('/admin/timbang');

        $response->assertOk()
            ->assertSee('<option value="mine">Jadwal saya</option>', false)
            ->assertSee('Sabtu, 05 Desember 2026 · 08:00 sampai 11:00 WIB · Pos Timbang Melati · Petugas: Pak RT Slamet')
            ->assertSee('Sabtu, 05 Desember 2026 · 08:00 sampai 11:00 WIB · Balai Warga · Petugas: Gary Hardyansyah');
        $response->assertViewHas('pendingRequests', fn ($requests): bool => $requests->pluck('is_my_schedule', 'id')->all() === [$own->id => true, $other->id => false]);
    }

    private function officer(): Profile
    {
        return Profile::where('role', 'officer')->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createResident(array $attributes = []): Profile
    {
        return Profile::create($attributes + [
            'tenant_id' => Tenant::where('code', 'bs-rt05-rw08')->firstOrFail()->id,
            'full_name' => 'Ibu Siti Aminah',
            'phone_number' => '081555444333',
            'rt' => '05',
            'rw' => '08',
            'house_number' => 'Blok D No. 12',
            'role' => 'resident',
            'balance' => 0,
            'pin_hash' => Hash::make('4321'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createCategory(array $attributes = []): WasteCategory
    {
        return WasteCategory::create($attributes + [
            'tenant_id' => Tenant::where('code', 'bs-rt05-rw08')->firstOrFail()->id,
            'name' => 'Kardus Uji',
            'unit' => 'kg',
            'price_per_unit' => 2000,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createSchedule(array $attributes = []): CollectionSchedule
    {
        return CollectionSchedule::factory()->create($attributes + [
            'tenant_id' => Tenant::where('code', 'bs-rt05-rw08')->firstOrFail()->id,
            'collection_date' => '2026-12-05',
            'location' => 'Pos Timbang Melati',
        ]);
    }

    private function createPendingRequest(Profile $resident, WasteCategory $category): DepositRequest
    {
        return DepositRequest::create([
            'tenant_id' => $resident->tenant_id,
            'resident_id' => $resident->id,
            'items' => [['category_id' => $category->id, 'weight' => 2]],
            'status' => DepositRequest::STATUS_PENDING,
        ]);
    }
}
