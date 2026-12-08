@extends('layouts.warga', ['title' => 'Jadwal Pengepulan · Si-BankSampah'])

@section('warga_content')
<div class="warga-profil-wrap">
    <div class="warga-page-header">
        <div>
            <span class="section-label">JADWAL POS TIMBANG</span>
            <h1>Jadwal Pengepulan</h1>
            <p>Bawa sampah terpilah Anda ke pos sesuai jadwal pada kalender.</p>
        </div>
    </div>

    @php($nextSchedule = $schedules->first())
    @if($nextSchedule)
        <section aria-labelledby="next-schedule-title" style="margin-top: 20px; background: #173f35; color: #ffffff; border-radius: 18px; padding: 18px 20px; display: flex; gap: 16px; align-items: center; flex-wrap: wrap;">
            <div style="flex: 0 0 64px; text-align: center; background: #c9ec72; color: #173f35; border-radius: 12px; padding: 8px 4px;">
                <strong style="display: block; font-size: 1.4rem; line-height: 1;">{{ $nextSchedule->collection_date->format('d') }}</strong>
                <small style="font-weight: 700;">{{ $nextSchedule->collection_date->translatedFormat('M Y') }}</small>
            </div>
            <div>
                <span style="font-size: 0.75rem; font-weight: 700; letter-spacing: .06em; color: #c9ec72;">JADWAL TERDEKAT</span>
                <h2 id="next-schedule-title" style="margin: 2px 0 4px; font-size: 1.1rem; color: #ffffff;">{{ $nextSchedule->title }}</h2>
                <p style="margin: 0; color: #d5e3da;">{{ $nextSchedule->collection_date->translatedFormat('l') }}, {{ $nextSchedule->timeRange() }} · {{ $nextSchedule->location }} · Petugas: {{ $nextSchedule->officerLabel() }}</p>
                @if($nextSchedule->notes)<p style="margin: 6px 0 0; color: #d5e3da; font-size: 0.9rem;">{{ $nextSchedule->notes }}</p>@endif
            </div>
        </section>
    @endif

    <div style="margin-top: 20px;">
        <x-collection-calendar :calendar="$calendar" route-name="warga.schedules.index" />
    </div>

    <section aria-labelledby="month-schedules-title" style="margin-top: 20px;">
        <h2 id="month-schedules-title" style="margin: 0 0 12px; font-size: 1.05rem; color: #10382d;">Jadwal {{ $calendar['month']->translatedFormat('F Y') }}</h2>
        @php($monthSchedules = collect($calendar['weeks'])->flatten(1)->where('inMonth', true)->pluck('schedules')->flatten(1))
        <div style="display: flex; flex-direction: column; gap: 10px;">
            @forelse($monthSchedules as $schedule)
                <article id="jadwal-{{ $schedule->id }}" tabindex="-1" class="warga-profile-card schedule-detail" style="background: #ffffff; border: 1px solid #dce6df; border-radius: 14px; padding: 14px 16px; display: flex; gap: 14px; align-items: flex-start; {{ $schedule->status === \App\Models\CollectionSchedule::STATUS_CANCELLED ? 'opacity: .75;' : '' }}">
                    <div style="flex: 0 0 54px; text-align: center; background: #ecf8d2; color: #173f35; border-radius: 10px; padding: 6px 4px;">
                        <strong style="display: block; font-size: 1.2rem; line-height: 1;">{{ $schedule->collection_date->format('d') }}</strong>
                        <small style="font-weight: 700;">{{ $schedule->collection_date->translatedFormat('D') }}</small>
                    </div>
                    <div style="min-width: 0;">
                        <h3 style="margin: 0 0 2px; font-size: 1rem; color: #10382d;">{{ $schedule->title }}
                            <span @class(['cal-status', $schedule->status]) style="font-size: 0.72rem; font-weight: 700; padding: 2px 8px; border-radius: 999px; margin-left: 6px;">{{ $schedule->statusLabel() }}</span>
                        </h3>
                        <p style="margin: 0; color: #17251f;">{{ $schedule->timeRange() }} · {{ $schedule->location }} · Petugas: {{ $schedule->officerLabel() }}</p>
                        @if($schedule->notes)<p style="margin: 4px 0 0; color: #5d6b63; font-size: 0.88rem;">{{ $schedule->notes }}</p>@endif
                    </div>
                </article>
            @empty
                <p class="warga-profile-card" style="background: #ffffff; border: 1px solid #dce6df; border-radius: 14px; padding: 16px; margin: 0; color: #5d6b63;">Belum ada jadwal pengepulan di bulan ini. Pengurus RT akan mengumumkannya di sini.</p>
            @endforelse
        </div>
    </section>
</div>

<style>
    .schedule-detail { scroll-margin-top: 1rem; }
    .schedule-detail:target { outline: 2px solid #2f815d; outline-offset: 2px; }
    .cal-status.scheduled { color: #1f6b4a; background: #e7f5ec; }
    .cal-status.done { color: #5d6b63; background: #eef1ef; }
    .cal-status.cancelled { color: #8f2d1c; background: #fbe9e5; }
</style>
@endsection
