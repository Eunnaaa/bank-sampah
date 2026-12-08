<?php

namespace App\Services;

use App\Models\CollectionSchedule;
use App\Models\Tenant;
use Carbon\CarbonImmutable;

class CollectionCalendar
{
    /**
     * Grid kalender satu bulan (Senin sampai Minggu) berisi jadwal pengepulan dan penanda jadwal operasional mingguan.
     *
     * @return array{month: CarbonImmutable, previous: string, next: string, today: string, weeks: list<list<array{date: string, day: int, inMonth: bool, isToday: bool, isPast: bool, isRoutine: bool, schedules: list<CollectionSchedule>}>>}
     */
    public function month(Tenant $tenant, ?string $requested): array
    {
        $timezone = config('app.business_timezone');
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $month = $this->parseMonth($requested, $timezone) ?? $today->startOfMonth();
        $start = $month->startOfWeek(CarbonImmutable::MONDAY);
        $end = $month->endOfMonth()->endOfWeek(CarbonImmutable::SUNDAY);

        $schedules = CollectionSchedule::forTenant($tenant->id)->with('officer:id,full_name')
            ->whereBetween('collection_date', [$start->toDateString(), $end->toDateString()])
            ->orderBy('collection_date')->orderBy('start_time')->get()
            ->groupBy(fn (CollectionSchedule $schedule): string => $schedule->collection_date->toDateString());

        $weeks = [];
        for ($day = $start; $day <= $end; $day = $day->addDay()) {
            $date = $day->toDateString();
            $weeks[intdiv($start->diffInDays($day), 7)][] = [
                'date' => $date,
                'day' => $day->day,
                'inMonth' => $day->month === $month->month,
                'isToday' => $day->equalTo($today),
                'isPast' => $day->lessThan($today),
                'isRoutine' => $tenant->collection_weekday !== null && $day->dayOfWeek === $tenant->collection_weekday,
                'schedules' => $schedules->get($date, collect())->all(),
            ];
        }

        return [
            'month' => $month,
            'previous' => $month->subMonth()->format('Y-m'),
            'next' => $month->addMonth()->format('Y-m'),
            'today' => $today->toDateString(),
            'weeks' => $weeks,
        ];
    }

    private function parseMonth(?string $requested, string $timezone): ?CarbonImmutable
    {
        if (! is_string($requested) || ! preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $requested, $m) || $m[1] < 2000 || $m[1] > 2100) {
            return null;
        }

        return CarbonImmutable::create((int) $m[1], (int) $m[2], 1, 0, 0, 0, $timezone);
    }
}
