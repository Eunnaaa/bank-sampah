<?php

namespace Tests\Feature;

use App\Models\DepositRequest;
use App\Models\Profile;
use App\Models\Transaction;
use App\Models\WasteCategory;
use App\Notifications\ResidentActivityNotification;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class ResidentNotificationTest extends TestCase
{
    public function test_resident_is_notified_when_a_payout_is_cancelled_and_reads_the_reason_in_the_portal(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $payout = Transaction::create(['resident_id' => $resident->id, 'type' => 'withdrawal', 'total_amount' => 4000, 'payout_status' => 'pending', 'payout_channel' => 'tunai']);

        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())
            ->post(route('admin.withdrawals.resolve', $payout), ['status' => 'cancelled', 'reason' => 'Kas pos sedang kosong'])->assertSessionHasNoErrors();

        $this->assertSame(1, $resident->unreadNotifications()->count());
        $this->actingAs($resident)->withSession(['resident_id' => $resident->id])->get(route('warga.notifications.index'))->assertOk()
            ->assertSee('Pencairan dibatalkan')->assertSee('Kas pos sedang kosong');
        $this->assertSame(0, $resident->unreadNotifications()->count());
    }

    public function test_resident_is_notified_when_a_deposit_request_is_rejected(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $request = DepositRequest::create(['tenant_id' => $resident->tenant_id, 'resident_id' => $resident->id, 'status' => 'pending',
            'items' => [['category_id' => WasteCategory::value('id'), 'weight' => 2]]]);

        $this->actingAs(Profile::where('role', 'officer')->firstOrFail())
            ->post(route('admin.deposit-requests.reject', $request), ['reason' => 'Sampah masih basah'])->assertSessionHas('success');

        $this->assertStringContainsString('Sampah masih basah', $resident->notifications()->sole()->data['message']);
    }

    public function test_admin_dashboard_warns_about_payouts_held_longer_than_two_days(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $old = Transaction::create(['resident_id' => $resident->id, 'type' => 'withdrawal', 'total_amount' => 4000, 'payout_status' => 'pending', 'payout_channel' => 'tunai']);
        $old->forceFill(['created_at' => now()->subDays(3)])->save();
        Transaction::create(['resident_id' => $resident->id, 'type' => 'withdrawal', 'total_amount' => 1000, 'payout_status' => 'pending', 'payout_channel' => 'tunai']);

        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())->get(route('admin.dashboard'))->assertOk()
            ->assertSee('1 pencairan tertahan lebih dari 2 hari');
    }

    public function test_notifications_page_groups_by_day_marks_new_items_and_paginates(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->notifications()->delete();
        $notifyAt = function (string $time, string $title) use ($resident): void {
            $this->travelTo(CarbonImmutable::parse($time, 'Asia/Jakarta'));
            $resident->notify(new ResidentActivityNotification($title, 'Rincian '.$title));
        };
        $notifyAt('2026-12-01 09:00', 'Setoran paling lama');
        foreach (range(1, 14) as $index) {
            $notifyAt('2026-12-02 08:'.str_pad((string) $index, 2, '0', STR_PAD_LEFT), "Setoran kemarin {$index}");
        }
        $notifyAt('2026-12-03 09:30', 'Jadwal hari ini');
        $this->travelTo(CarbonImmutable::parse('2026-12-03 10:00', 'Asia/Jakarta'));
        $this->withSession(['resident_id' => $resident->id]);

        $this->get(route('warga.notifications.index'))->assertOk()
            ->assertSee('16 pemberitahuan baru')
            ->assertSeeInOrder(['Hari ini', 'Jadwal hari ini', 'Baru', '09:30', 'Kemarin', 'Setoran kemarin 14'])
            ->assertDontSee('Setoran paling lama');
        // Hanya 15 notifikasi di halaman pertama yang ditandai terbaca; notifikasi
        // tertua di halaman kedua tetap belum terbaca sampai halamannya dibuka.
        $this->assertSame(1, $resident->unreadNotifications()->count());
        $this->get(route('warga.notifications.index', ['page' => 2]))->assertOk()
            ->assertSee('Selasa, 01 Desember 2026')->assertSee('Setoran paling lama')
            ->assertSee('1 pemberitahuan baru')->assertSee('class="notif-new"', false);
        $this->assertSame(0, $resident->unreadNotifications()->count());
    }
}
