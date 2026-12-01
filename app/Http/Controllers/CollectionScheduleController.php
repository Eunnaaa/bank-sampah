<?php

namespace App\Http\Controllers;

use App\Http\Requests\CollectionScheduleRequest;
use App\Models\AuditLog;
use App\Models\CollectionSchedule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class CollectionScheduleController extends Controller
{
    public function index(Request $request): View
    {
        $tenantId = $request->user()->tenant_id;

        return view('admin.jadwal', [
            'upcoming' => CollectionSchedule::forTenant($tenantId)->upcoming()->with('creator:id,full_name')->get(),
            'past' => CollectionSchedule::forTenant($tenantId)
                ->whereDate('collection_date', '<', now(config('app.business_timezone'))->toDateString())
                ->latest('collection_date')->take(10)->get(),
        ]);
    }

    public function store(CollectionScheduleRequest $request): RedirectResponse
    {
        DB::transaction(function () use ($request): void {
            $schedule = CollectionSchedule::create($request->validated() + [
                'tenant_id' => $request->user()->tenant_id, 'created_by' => $request->user()->id,
            ]);
            $this->audit($request, $schedule, 'CREATE_COLLECTION_SCHEDULE', 'Menambah jadwal pengepulan');
        });

        return back()->with('success', 'Jadwal pengepulan ditambahkan.');
    }

    public function update(CollectionScheduleRequest $request, string $id): RedirectResponse
    {
        DB::transaction(function () use ($request, $id): void {
            $schedule = CollectionSchedule::forTenant($request->user()->tenant_id)->lockForUpdate()->findOrFail($id);
            $schedule->update($request->validated());
            $this->audit($request, $schedule, 'UPDATE_COLLECTION_SCHEDULE', 'Mengubah jadwal pengepulan');
        });

        return back()->with('success', 'Jadwal pengepulan diperbarui.');
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        DB::transaction(function () use ($request, $id): void {
            $schedule = CollectionSchedule::forTenant($request->user()->tenant_id)->lockForUpdate()->findOrFail($id);
            $this->audit($request, $schedule, 'DELETE_COLLECTION_SCHEDULE', 'Menghapus jadwal pengepulan');
            $schedule->delete();
        });

        return back()->with('success', 'Jadwal pengepulan dihapus.');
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
            'details' => "{$verb}: {$schedule->title}, {$schedule->collection_date->translatedFormat('d M Y')} {$schedule->timeRange()} di {$schedule->location}",
            'ip_address' => $request->ip(),
        ]);
    }
}
