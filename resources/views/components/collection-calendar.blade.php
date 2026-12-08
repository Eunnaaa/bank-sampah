@props(['calendar', 'routeName', 'editable' => false, 'routineLabel' => null])

<section class="collection-calendar" aria-labelledby="calendar-title">
    <div class="cal-head">
        <h2 id="calendar-title">{{ $calendar['month']->translatedFormat('F Y') }}</h2>
        <nav class="cal-nav" aria-label="Navigasi bulan">
            <a class="btn-outline-small" href="{{ route($routeName, ['bulan' => $calendar['previous']]) }}" aria-label="Bulan sebelumnya">&lsaquo;</a>
            <a class="btn-outline-small" href="{{ route($routeName) }}">Hari ini</a>
            <a class="btn-outline-small" href="{{ route($routeName, ['bulan' => $calendar['next']]) }}" aria-label="Bulan berikutnya">&rsaquo;</a>
        </nav>
    </div>
    <div class="cal-legend">
        <span><i class="dot scheduled"></i> Terjadwal</span>
        <span><i class="dot done"></i> Selesai</span>
        <span><i class="dot cancelled"></i> Dibatalkan</span>
        @if($routineLabel)<span><i class="dot routine"></i> {{ $routineLabel }}</span>@endif
    </div>
    <div class="cal-grid" role="grid">
        @foreach(['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'] as $weekday)
            <div class="cal-weekday" role="columnheader">{{ $weekday }}</div>
        @endforeach
        @foreach($calendar['weeks'] as $week)
            @foreach($week as $day)
                @php
                    $firstSchedule = $editable ? null : ($day['schedules'][0] ?? null);
                @endphp
                <div role="gridcell" @class(['cal-day', 'is-outside' => ! $day['inMonth'], 'is-today' => $day['isToday'], 'is-past' => $day['isPast'], 'is-routine' => $day['isRoutine'], 'has-details' => $firstSchedule !== null])>
                    <div class="cal-day-top">
                        <span class="cal-date">{{ $day['day'] }}</span>
                        @if($editable && ! $day['isPast'])
                            <button type="button" class="cal-add" @click="openCreate('{{ $day['date'] }}')" aria-label="Tambah jadwal {{ \Carbon\Carbon::parse($day['date'])->translatedFormat('d F Y') }}">+</button>
                        @endif
                    </div>
                    @if($day['isRoutine'])<span class="cal-routine">Rutin</span>@endif
                    @foreach($day['schedules'] as $schedule)
                        @if($editable)
                            @php
                                $scheduleData = [
                                    'update_url' => route('admin.schedules.update', $schedule),
                                    'delete_url' => route('admin.schedules.destroy', $schedule),
                                    'title' => $schedule->title,
                                    'collection_date' => $schedule->collection_date->toDateString(),
                                    'start_time' => substr($schedule->start_time, 0, 5),
                                    'end_time' => $schedule->end_time ? substr($schedule->end_time, 0, 5) : '',
                                    'location' => $schedule->location,
                                    'officer_id' => $schedule->officer_id ?? '',
                                    'notes' => $schedule->notes ?? '',
                                    'status' => $schedule->status,
                                    'is_past' => $day['isPast'],
                                ];
                            @endphp
                            <button type="button" class="cal-event {{ $schedule->status }}" data-schedule="{{ Js::encode($scheduleData) }}" @click="openEdit">
                                <strong>{{ substr($schedule->start_time, 0, 5) }}</strong> {{ $schedule->title }}
                            </button>
                        @else
                            <span class="cal-event {{ $schedule->status }}" title="{{ $schedule->title }} · {{ $schedule->timeRange() }} · {{ $schedule->location }} · Petugas: {{ $schedule->officerLabel() }}"><strong>{{ substr($schedule->start_time, 0, 5) }}</strong> {{ $schedule->title }}</span>
                        @endif
                    @endforeach
                    @if($firstSchedule)
                        <a class="cal-detail-link"
                            href="{{ $day['inMonth'] ? '' : route($routeName, ['bulan' => substr($day['date'], 0, 7)]) }}#jadwal-{{ $firstSchedule->id }}"
                            aria-label="Lihat jadwal {{ $firstSchedule->collection_date->translatedFormat('d F Y') }}"></a>
                    @endif
                </div>
            @endforeach
        @endforeach
    </div>
</section>

<style>
    .collection-calendar { background: #fff; border: 1px solid #dce6df; border-radius: 16px; padding: 16px; }
    .cal-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
    .cal-head h2 { margin: 0; font: 800 1.15rem 'Manrope', sans-serif; color: #173f35; }
    .cal-nav { display: flex; gap: 6px; }
    .cal-legend { display: flex; flex-wrap: wrap; gap: 14px; margin: 10px 0 12px; font-size: 12px; color: #5d6b63; }
    .cal-legend .dot { display: inline-block; width: 9px; height: 9px; border-radius: 50%; margin-right: 4px; vertical-align: middle; }
    .dot.scheduled { background: #2f815d; } .dot.done { background: #8a9a91; } .dot.cancelled { background: #c4543a; } .dot.routine { background: #c9ec72; border: 1px solid #9fc24a; }
    .cal-grid { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 4px; }
    .cal-weekday { padding: 4px; text-align: center; font-size: 12px; font-weight: 700; color: #5d6b63; }
    .cal-day { min-height: 96px; padding: 6px; border: 1px solid #e5e9e5; border-radius: 10px; background: #fff; display: flex; flex-direction: column; gap: 3px; min-width: 0; }
    .cal-day.is-outside { background: #f7faf7; } .cal-day.is-outside .cal-date { color: #a3b0a8; }
    .cal-day.is-past .cal-date { color: #98a39c; }
    .cal-day.is-routine { background: #f6fbe9; }
    .cal-day.is-today { border-color: #173f35; box-shadow: inset 0 0 0 1px #173f35; }
    .cal-day-top { display: flex; align-items: center; justify-content: space-between; }
    .cal-date { font-weight: 700; font-size: 13px; color: #17251f; }
    .cal-day.has-details { position: relative; }
    .cal-day.has-details .cal-date { color: #173f35; text-decoration: underline; text-underline-offset: 2px; }
    .cal-detail-link { position: absolute; inset: 0 0 auto; min-height: 1.65rem; border-radius: inherit; }
    .cal-detail-link:focus-visible { outline: 2px solid #173f35; outline-offset: 1px; }
    .cal-day.is-today .cal-date { background: #173f35; color: #fff; border-radius: 999px; padding: 1px 7px; }
    .cal-add { width: 22px; height: 22px; border: 1px dashed #9fb8a8; border-radius: 6px; background: transparent; color: #286553; font-weight: 700; cursor: pointer; line-height: 1; }
    .cal-add:hover, .cal-add:focus-visible { background: #ecf8d2; border-style: solid; }
    .cal-routine { align-self: flex-start; font-size: 10px; font-weight: 700; color: #4d6b16; background: #e3f4b8; border-radius: 999px; padding: 1px 6px; }
    .cal-event { display: block; width: 100%; text-align: left; border: 0; border-left: 3px solid #2f815d; border-radius: 6px; padding: 3px 5px; font-size: 11.5px; line-height: 1.3; background: #e9f5ee; color: #173f35; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; cursor: default; }
    button.cal-event { cursor: pointer; }
    .cal-event.done { border-color: #8a9a91; background: #eef1ef; color: #5d6b63; }
    .cal-event.cancelled { border-color: #c4543a; background: #fbe9e5; color: #8f2d1c; text-decoration: line-through; }
    @media (max-width: 720px) {
        .cal-day { min-height: 54px; padding: 4px; }
        .cal-detail-link { inset: 0; }
        .cal-event { font-size: 0; padding: 0; height: 6px; border-left-width: 0; border-radius: 3px; background: #2f815d; }
        .cal-event.done { background: #8a9a91; } .cal-event.cancelled { background: #c4543a; }
        .cal-routine { font-size: 0; padding: 0; width: 6px; height: 6px; background: #9fc24a; }
        .cal-add { width: 18px; height: 18px; font-size: 11px; }
    }
</style>
