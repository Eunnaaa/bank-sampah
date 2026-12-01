@extends('layouts.warga', ['title' => 'Jadwal Pengepulan · Si-BankSampah'])

@section('warga_content')
<div class="warga-profil-wrap">
    <div class="warga-page-header">
        <div>
            <span class="section-label">JADWAL POS TIMBANG</span>
            <h1>Jadwal Pengepulan</h1>
            <p>Bawa sampah terpilah Anda ke pos sesuai jadwal di bawah.</p>
        </div>
    </div>
    <section aria-label="Jadwal mendatang" style="display: flex; flex-direction: column; gap: 12px; margin-top: 20px;">
        @forelse($schedules as $schedule)
            <article class="warga-profile-card" style="background: #ffffff; border: 1px solid #dce6df; border-radius: 18px; padding: 18px 20px; display: flex; gap: 16px; align-items: flex-start;">
                <div style="flex: 0 0 64px; text-align: center; background: #ecf8d2; color: #173f35; border-radius: 12px; padding: 8px 4px;">
                    <strong style="display: block; font-size: 1.4rem; line-height: 1;">{{ $schedule->collection_date->format('d') }}</strong>
                    <small style="font-weight: 700;">{{ $schedule->collection_date->translatedFormat('M Y') }}</small>
                </div>
                <div>
                    <h2 style="margin: 0 0 4px; font-size: 1.05rem; color: #10382d;">{{ $schedule->title }}</h2>
                    <p style="margin: 0; color: #17251f;">{{ $schedule->collection_date->translatedFormat('l') }}, {{ $schedule->timeRange() }} · {{ $schedule->location }}</p>
                    @if($schedule->notes)<p style="margin: 6px 0 0; color: #5d6b63; font-size: 0.9rem;">{{ $schedule->notes }}</p>@endif
                    @if($schedule->collection_date->isSameDay(now(config('app.business_timezone'))))<span style="display: inline-block; margin-top: 8px; font-size: 0.75rem; font-weight: 700; padding: 3px 8px; border-radius: 999px; color: #1f6b4a; background: #e7f5ec;">Hari ini</span>@endif
                </div>
            </article>
        @empty
            <p class="warga-profile-card" style="background: #ffffff; border: 1px solid #dce6df; border-radius: 18px; padding: 20px; margin: 0; color: #5d6b63;">Belum ada jadwal pengepulan. Pengurus RT akan mengumumkannya di sini.</p>
        @endforelse
    </section>
</div>
@endsection
