<?php

namespace Tests\Feature;

use App\Models\CollectionSchedule;
use App\Models\Profile;
use Carbon\CarbonImmutable;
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

    public function test_resident_sees_only_upcoming_schedules_of_their_own_rt(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00', 'Asia/Jakarta'));
        $resident = Profile::where('role', 'resident')->firstOrFail();
        CollectionSchedule::query()->delete();
        $own = CollectionSchedule::factory()->state(['tenant_id' => $resident->tenant_id]);
        $own->create(['collection_date' => '2026-12-01', 'location' => 'Jadwal Kemarin']);
        $own->create(['collection_date' => '2026-12-02', 'location' => 'Jadwal Hari Ini']);
        $own->create(['collection_date' => '2026-12-12', 'location' => 'Jadwal Pekan Depan']);
        CollectionSchedule::factory()->create(['collection_date' => '2026-12-05', 'location' => 'Jadwal RT Sebelah']);

        $this->get(route('warga.schedules.index'))->assertRedirect(route('warga.login'));
        $this->withSession(['resident_id' => $resident->id])->get(route('warga.schedules.index'))->assertOk()
            ->assertSeeInOrder(['Jadwal Hari Ini', 'Jadwal Pekan Depan'])
            ->assertDontSee('Jadwal Kemarin')
            ->assertDontSee('Jadwal RT Sebelah');
        $this->get(route('warga.dashboard'))->assertOk()->assertSee('Jadwal Hari Ini')->assertSee(route('warga.schedules.index'));
    }
}
