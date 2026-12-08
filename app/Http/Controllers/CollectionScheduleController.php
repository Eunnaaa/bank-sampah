<?php

namespace App\Http\Controllers;

use App\Http\Requests\CollectionScheduleRequest;
use App\Models\AuditLog;
use App\Models\CollectionSchedule;
use App\Models\Profile;
use App\Models\Tenant;
use App\Notifications\ResidentActivityNotification;
use App\Services\CollectionCalendar;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\View\View;

class CollectionScheduleController extends Controller
{
    public function index(Request $request, CollectionCalendar $calendar): View
    {
        $tenant = Tenant::findOrFail($request->user()->tenant_id);

        return view('admin.jadwal', [
            'calendar' => $calendar->month($tenant, $request->query('bulan')),
            'tenant' => $tenant,
            'staff' => Profile::forTenant($tenant->id)->whereIn('role', ['admin', 'officer'])->active()->orderBy('full_name')->get(['id', 'full_name', 'role']),
        ]);
    }

    public function store(CollectionScheduleRequest $request): RedirectResponse
    {
        $schedule = DB::transaction(function () use ($request): CollectionSchedule {
            $schedule = CollectionSchedule::create($request->validated() + [
                'tenant_id' => $request->user()->tenant_id, 'created_by' => $request->user()->id,
            ]);
            $this->audit($request, $schedule, 'CREATE_COLLECTION_SCHEDULE', 'Menambah jadwal pengepulan');
            $this->notifyResidents($schedule, 'Jadwal pengepulan baru');

            return $schedule;
        });

        return redirect()->route('admin.schedules.index', ['bulan' => $schedule->collection_date->format('Y-m')])->with('success', 'Jadwal pengepulan ditambahkan.');
    }

    public function update(CollectionScheduleRequest $request, string $id): RedirectResponse
    {
        $schedule = DB::transaction(function () use ($request, $id): CollectionSchedule {
            $schedule = CollectionSchedule::forTenant($request->user()->tenant_id)->lockForUpdate()->findOrFail($id);
            $before = $this->residentFacingDetails($schedule);
            $schedule->update($request->validated());
            $changedForResidents = $before !== $this->residentFacingDetails($schedule);
            $this->audit($request, $schedule, 'UPDATE_COLLECTION_SCHEDULE', 'Mengubah jadwal pengepulan');

            if ($changedForResidents && $schedule->status !== CollectionSchedule::STATUS_DONE) {
                $this->notifyResidents($schedule, $schedule->status === CollectionSchedule::STATUS_CANCELLED ? 'Jadwal pengepulan dibatalkan' : 'Jadwal pengepulan diubah');
            }

            return $schedule;
        });

        return redirect()->route('admin.schedules.index', ['bulan' => $schedule->collection_date->format('Y-m')])->with('success', 'Jadwal pengepulan diperbarui.');
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $month = DB::transaction(function () use ($request, $id): string {
            $schedule = CollectionSchedule::forTenant($request->user()->tenant_id)->lockForUpdate()->findOrFail($id);
            $this->audit($request, $schedule, 'DELETE_COLLECTION_SCHEDULE', 'Menghapus jadwal pengepulan');
            $schedule->delete();

            return $schedule->collection_date->format('Y-m');
        });

        return redirect()->route('admin.schedules.index', ['bulan' => $month])->with('success', 'Jadwal pengepulan dihapus.');
    }

    private function audit(Request $request, CollectionSchedule $schedule, string $action, string $verb): void
    {
        AuditLog::create([
            'actor_id' => $request->user()->id,
            'tenant_id' => $schedule->tenant_id,
            'actor_name' => $request->user()->full_name,
            'action' => $action,
            'target_type' => 'collection_schedule',
            'target_id' => $schedule->id,
            'details' => "{$verb}: {$schedule->title}, {$schedule->collection_date->translatedFormat('d M Y')} {$schedule->timeRange()} di {$schedule->location}, petugas {$schedule->officerLabel()} ({$schedule->statusLabel()})",
            'ip_address' => $request->ip(),
        ]);
    }

    /**
     * @return array{date: string, time: string, location: string, officer: ?string, status: string}
     */
    private function residentFacingDetails(CollectionSchedule $schedule): array
    {
        return ['date' => $schedule->collection_date->toDateString(), 'time' => $schedule->timeRange(), 'location' => $schedule->location, 'officer' => $schedule->officer_id, 'status' => $schedule->status];
    }

    private function notifyResidents(CollectionSchedule $schedule, string $title): void
    {
        $residents = Profile::forTenant($schedule->tenant_id)->where('role', 'resident')->active()->get();
        Notification::send($residents, new ResidentActivityNotification($title,
            "{$schedule->title}: {$schedule->collection_date->translatedFormat('l, d F Y')}, {$schedule->timeRange()} di {$schedule->location}. Petugas: {$schedule->officerLabel()}.",
            route('warga.schedules.index', ['bulan' => $schedule->collection_date->format('Y-m')])));
    }
}
