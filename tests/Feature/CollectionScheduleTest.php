<?php

namespace Tests\Feature;

use App\Models\CollectionSchedule;
use App\Models\Profile;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CollectionScheduleTest extends TestCase
{
    public function test_officer_creates_updates_and_deletes_a_collection_schedule(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00', 'Asia/Jakarta'));
        $this->actingAs(Profile::where('role', 'officer')->firstOrFail());
        $payload = ['title' => 'Penimbangan rutin', 'collection_date' => '2026-12-05', 'start_time' => '08:00', 'end_time' => '11:00', 'location' => 'Pos Timbang Melati'];

        $this->post(route('admin.schedules.store'), $payload)->assertSessionHasNoErrors()->assertSessionHas('success');
        $schedule = CollectionSchedule::where('title', 'Penimbangan rutin')->where('location', 'Pos Timbang Melati')->whereDate('collection_date', '2026-12-05')->sole();
        $this->put(route('admin.schedules.update', $schedule), ['location' => 'Balai Warga'] + $payload)->assertSessionHasNoErrors();
        $this->assertSame('Balai Warga', $schedule->fresh()->location);
        $this->get(route('admin.schedules.index'))->assertOk()->assertSee('Balai Warga');

        $this->delete(route('admin.schedules.destroy', $schedule))->assertSessionHas('success');
        $this->assertModelMissing($schedule);
        foreach (['CREATE_COLLECTION_SCHEDULE', 'UPDATE_COLLECTION_SCHEDULE', 'DELETE_COLLECTION_SCHEDULE'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => $action, 'target_id' => $schedule->id]);
        }
    }

    public function test_schedule_needs_a_future_date_and_an_end_time_after_the_start(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00', 'Asia/Jakarta'));
        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())->post(route('admin.schedules.store'), [
            'title' => 'Penimbangan', 'collection_date' => '2026-12-01', 'start_time' => '10:00', 'end_time' => '09:00', 'location' => 'Pos RT',
        ])->assertSessionHasErrors([
            'collection_date' => 'Tanggal pengepulan tidak boleh sebelum hari ini.',
            'end_time' => 'Jam selesai harus setelah jam mulai.',
        ]);

        $this->assertDatabaseMissing('collection_schedules', ['location' => 'Pos RT']);
    }

    public function test_staff_cannot_change_another_rts_schedule(): void
    {
        $other = CollectionSchedule::factory()->create(['location' => 'Pos lain']);
        $this->actingAs(Profile::where('role', 'officer')->firstOrFail());

        $this->put(route('admin.schedules.update', $other), ['title' => 'Ubah', 'collection_date' => now()->addDay()->toDateString(), 'start_time' => '08:00', 'location' => 'X'])->assertNotFound();
        $this->delete(route('admin.schedules.destroy', $other))->assertNotFound();
        $this->get(route('admin.schedules.index'))->assertOk()->assertDontSee('Pos lain');
    }

    public function test_resident_calendar_shows_own_rt_month_and_next_active_schedule(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00', 'Asia/Jakarta'));
        $resident = Profile::where('role', 'resident')->firstOrFail();
        CollectionSchedule::query()->delete();
        $own = CollectionSchedule::factory()->state(['tenant_id' => $resident->tenant_id]);
        $own->create(['title' => 'Jadwal Kemarin', 'collection_date' => '2026-12-01']);
        $cancelled = $own->create(['title' => 'Jadwal Batal', 'collection_date' => '2026-12-03', 'status' => CollectionSchedule::STATUS_CANCELLED]);
        $adjacent = $own->create(['title' => 'Jadwal Awal Januari', 'collection_date' => '2027-01-01', 'status' => CollectionSchedule::STATUS_CANCELLED]);
        $own->create(['title' => 'Jadwal Pekan Depan', 'collection_date' => '2026-12-12']);
        $own->create(['title' => 'Jadwal Januari', 'collection_date' => '2027-01-09']);
        CollectionSchedule::factory()->create(['title' => 'Jadwal RT Sebelah', 'collection_date' => '2026-12-05']);

        $this->get(route('warga.schedules.index'))->assertRedirect(route('warga.login'));
        $page = $this->withSession(['resident_id' => $resident->id])->get(route('warga.schedules.index'))->assertOk();
        $page->assertSeeInOrder(['JADWAL TERDEKAT', 'Jadwal Pekan Depan', 'Desember 2026'])
            ->assertSee('Jadwal Kemarin')
            ->assertSee('Dibatalkan')
            ->assertSee('href="#jadwal-'.$cancelled->id.'"', false)
            ->assertSee('id="jadwal-'.$cancelled->id.'"', false)
            ->assertSee('href="'.route('warga.schedules.index', ['bulan' => '2027-01']).'#jadwal-'.$adjacent->id.'"', false)
            ->assertDontSee('Jadwal RT Sebelah')
            ->assertDontSee('Jadwal Januari')
            ->assertDontSee(route('admin.schedules.store'));
        $this->get(route('warga.schedules.index', ['bulan' => '2027-01']))->assertOk()->assertSee('Januari 2027')->assertSee('Jadwal Januari')
            ->assertSee('id="jadwal-'.$adjacent->id.'"', false);
        $this->get(route('warga.dashboard'))->assertOk()->assertSee('Jadwal Pekan Depan')->assertDontSee('Jadwal Batal');
    }

    public function test_staff_calendar_navigates_months_and_marks_the_routine_weekday(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00', 'Asia/Jakarta'));
        $officer = Profile::where('role', 'officer')->firstOrFail();
        $officer->tenant->update(['collection_weekday' => CarbonImmutable::SATURDAY]);
        CollectionSchedule::factory()->state(['tenant_id' => $officer->tenant_id])->create(['title' => 'Pengepulan Januari', 'collection_date' => '2027-01-16']);
        $this->actingAs($officer);

        $this->get(route('admin.schedules.index'))->assertOk()->assertSee('Desember 2026')->assertSee('Rutin')
            ->assertSee('Jadwal operasional rutin')->assertDontSee('Pengepulan Januari');
        $this->get(route('admin.schedules.index', ['bulan' => '2027-01']))->assertOk()->assertSee('Januari 2027')->assertSee('Pengepulan Januari');
        $this->get(route('admin.schedules.index', ['bulan' => '2027-13']))->assertOk()->assertSee('Desember 2026');
    }

    public function test_past_schedule_can_be_marked_done_but_not_moved_to_another_past_date(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00', 'Asia/Jakarta'));
        $admin = Profile::where('role', 'admin')->firstOrFail();
        $schedule = CollectionSchedule::factory()->state(['tenant_id' => $admin->tenant_id])->create(['collection_date' => '2026-11-28', 'start_time' => '08:00']);
        $payload = ['title' => $schedule->title, 'collection_date' => '2026-11-28', 'start_time' => '08:00', 'location' => $schedule->location];
        $this->actingAs($admin);

        $this->put(route('admin.schedules.update', $schedule), $payload + ['status' => CollectionSchedule::STATUS_DONE])
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.schedules.index', ['bulan' => '2026-11']));
        $this->assertSame(CollectionSchedule::STATUS_DONE, $schedule->fresh()->status);
        $this->assertSame(0, Profile::where('role', 'resident')->where('tenant_id', $admin->tenant_id)->firstOrFail()->notifications()->count());

        $this->put(route('admin.schedules.update', $schedule), ['collection_date' => '2026-11-27'] + $payload)
            ->assertSessionHasErrors(['collection_date' => 'Tanggal pengepulan tidak boleh sebelum hari ini.']);
        $this->put(route('admin.schedules.update', $schedule), ['status' => 'hilang'] + $payload)
            ->assertSessionHasErrors(['status' => 'Status yang dipilih tidak valid.']);
        $this->assertTrue($schedule->fresh()->collection_date->isSameDay('2026-11-28'));
    }

    public function test_residents_of_the_rt_are_notified_when_a_schedule_is_created_changed_or_cancelled(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00', 'Asia/Jakarta'));
        $officer = Profile::where('role', 'officer')->firstOrFail();
        $resident = Profile::where('role', 'resident')->where('tenant_id', $officer->tenant_id)->firstOrFail();
        $otherResident = Profile::factory()->create(['role' => 'resident']);
        $payload = ['title' => 'Penimbangan rutin', 'collection_date' => '2026-12-05', 'start_time' => '08:00', 'location' => 'Pos RT'];
        $titles = fn (): array => $resident->fresh()->notifications()->oldest()->get()->pluck('data.title')->all();
        $this->actingAs($officer);

        $this->post(route('admin.schedules.store'), $payload)->assertSessionHasNoErrors();
        $schedule = CollectionSchedule::where('location', 'Pos RT')->sole();
        $this->put(route('admin.schedules.update', $schedule), ['notes' => 'Bawa karung sendiri'] + $payload)->assertSessionHasNoErrors();
        $this->put(route('admin.schedules.update', $schedule), ['start_time' => '09:00'] + $payload)->assertSessionHasNoErrors();
        $this->put(route('admin.schedules.update', $schedule), ['start_time' => '09:00', 'status' => CollectionSchedule::STATUS_CANCELLED] + $payload)->assertSessionHasNoErrors();

        $this->assertSame(['Jadwal pengepulan baru', 'Jadwal pengepulan diubah', 'Jadwal pengepulan dibatalkan'], $titles());
        $this->assertSame(0, $otherResident->notifications()->count());
    }

    public function test_admin_assigns_an_officer_and_residents_are_told_who_is_on_duty(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00', 'Asia/Jakarta'));
        $admin = Profile::where('role', 'admin')->firstOrFail();
        $officer = Profile::where('role', 'officer')->firstOrFail();
        $resident = Profile::where('role', 'resident')->where('tenant_id', $admin->tenant_id)->firstOrFail();
        $payload = ['title' => 'Penimbangan rutin', 'collection_date' => '2026-12-05', 'start_time' => '08:00', 'end_time' => '11:00', 'location' => 'Pos RT'];
        $this->actingAs($admin);

        $this->post(route('admin.schedules.store'), $payload + ['officer_id' => $officer->id])->assertSessionHasNoErrors();
        $schedule = CollectionSchedule::where('location', 'Pos RT')->sole();
        $this->put(route('admin.schedules.update', $schedule), $payload + ['officer_id' => ''])->assertSessionHasNoErrors();

        $this->assertNull($schedule->fresh()->officer_id);
        $this->assertSame([
            'Penimbangan rutin: Sabtu, 05 Desember 2026, 08:00 sampai 11:00 WIB di Pos RT. Petugas: Pak RT Slamet.',
            'Penimbangan rutin: Sabtu, 05 Desember 2026, 08:00 sampai 11:00 WIB di Pos RT. Petugas: Semua petugas.',
        ], $resident->notifications()->oldest()->get()->pluck('data.message')->all());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'CREATE_COLLECTION_SCHEDULE', 'target_id' => $schedule->id,
            'details' => 'Menambah jadwal pengepulan: Penimbangan rutin, 05 Des 2026 08:00 sampai 11:00 WIB di Pos RT, petugas Pak RT Slamet (Terjadwal)',
        ]);
    }

    public function test_residents_see_the_officer_on_duty_in_the_schedule_calendar(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00', 'Asia/Jakarta'));
        $resident = Profile::where('role', 'resident')->firstOrFail();
        CollectionSchedule::factory()->create([
            'tenant_id' => $resident->tenant_id, 'collection_date' => '2026-12-05', 'location' => 'Pos Melati',
            'officer_id' => Profile::where('role', 'officer')->firstOrFail()->id,
        ]);

        $this->withSession(['resident_id' => $resident->id])->get(route('warga.schedules.index'))->assertOk()
            ->assertSee('08:00 sampai 11:00 WIB · Pos Melati · Petugas: Pak RT Slamet');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    #[DataProvider('ineligibleOfficers')]
    public function test_schedule_rejects_an_officer_who_is_not_active_staff_of_the_rt(array $attributes, bool $ownTenant): void
    {
        $admin = Profile::where('role', 'admin')->firstOrFail();
        $candidate = Profile::factory()->create($attributes + ($ownTenant ? ['tenant_id' => $admin->tenant_id] : []));

        $this->actingAs($admin)->post(route('admin.schedules.store'), [
            'title' => 'Penimbangan', 'collection_date' => now(config('app.business_timezone'))->addDay()->toDateString(),
            'start_time' => '08:00', 'location' => 'Pos Uji', 'officer_id' => $candidate->id,
        ])->assertSessionHasErrors(['officer_id' => 'Pilih petugas aktif dari RT Anda.']);

        $this->assertDatabaseMissing('collection_schedules', ['location' => 'Pos Uji']);
    }

    /**
     * @return array<string, array{array<string, mixed>, bool}>
     */
    public static function ineligibleOfficers(): array
    {
        return [
            'officer of another RT' => [['role' => 'officer'], false],
            'deactivated officer' => [['role' => 'officer', 'deactivated_at' => '2026-12-01 08:00:00'], true],
            'resident' => [[], true],
        ];
    }

    public function test_deactivating_an_officer_opens_their_upcoming_schedules_to_all_staff(): void
    {
        $admin = Profile::where('role', 'admin')->firstOrFail();
        $officer = Profile::where('role', 'officer')->firstOrFail();
        $own = CollectionSchedule::factory()->state(['tenant_id' => $admin->tenant_id, 'officer_id' => $officer->id]);
        $upcoming = $own->create();
        $done = $own->create(['status' => CollectionSchedule::STATUS_DONE]);

        $this->actingAs($admin)->post(route('admin.officers.deactivate', $officer))->assertSessionHas('success');

        $this->assertNull($upcoming->fresh()->officer_id);
        $this->assertSame($officer->id, $done->fresh()->officer_id);
    }

    public function test_scheduled_command_marks_only_past_scheduled_collections_as_done(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-03 00:05', 'Asia/Jakarta'));
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $own = CollectionSchedule::factory()->state(['tenant_id' => $resident->tenant_id]);
        $yesterday = $own->create(['collection_date' => '2026-12-02']);
        $cancelled = $own->create(['collection_date' => '2026-12-01', 'status' => CollectionSchedule::STATUS_CANCELLED]);
        $today = $own->create(['collection_date' => '2026-12-03']);

        $this->artisan('bank-sampah:complete-past-collection-schedules')->assertSuccessful();

        $this->assertSame(CollectionSchedule::STATUS_DONE, $yesterday->fresh()->status);
        $this->assertSame(CollectionSchedule::STATUS_CANCELLED, $cancelled->fresh()->status);
        $this->assertSame(CollectionSchedule::STATUS_SCHEDULED, $today->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'COMPLETE_COLLECTION_SCHEDULE', 'target_id' => $yesterday->id, 'actor_id' => 'system:scheduler']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'COMPLETE_COLLECTION_SCHEDULE', 'target_id' => $cancelled->id]);
        $this->assertSame(0, $resident->notifications()->count());
    }

    public function test_past_collection_schedules_are_completed_every_night_in_business_time(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'bank-sampah:complete-past-collection-schedules'));

        $this->assertNotNull($event);
        $this->assertSame('5 0 * * *', $event->expression);
        $this->assertSame('Asia/Jakarta', $event->timezone);
    }
}
