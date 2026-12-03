@extends('layouts.warga', ['title' => 'Pemberitahuan · Si-BankSampah'])

@php
    $timezone = config('app.business_timezone');
    $today = now($timezone)->startOfDay();
    $groups = $notifications->getCollection()->groupBy(fn ($notification) => $notification->created_at->timezone($timezone)->toDateString());
    $appearance = function (string $title): array {
        $title = mb_strtolower($title);

        return match (true) {
            str_contains($title, 'ditolak'), str_contains($title, 'dibatalkan') => ['alert-circle', 'is-danger'],
            str_contains($title, 'dikoreksi') => ['edit', 'is-warning'],
            str_starts_with($title, 'jadwal') => ['clock', 'is-info'],
            str_starts_with($title, 'pencairan') => ['withdrawal', 'is-success'],
            str_starts_with($title, 'setoran') => ['deposit', 'is-success'],
            default => ['message-square', 'is-neutral'],
        };
    };
@endphp

@section('warga_content')
<div class="warga-profil-wrap notif-page">
    <div class="warga-page-header notif-header">
        <div>
            <span class="section-label">PEMBERITAHUAN</span>
            <h1>Pemberitahuan</h1>
            <p>Kabar terbaru tentang setoran, pencairan, dan jadwal pengepulan Anda.</p>
        </div>
        @if($unreadCount > 0)
            <span class="notif-unread-chip">{{ $unreadCount }} pemberitahuan baru</span>
        @endif
    </div>

    @forelse($groups as $date => $items)
        @php($day = \Carbon\CarbonImmutable::parse($date, $timezone))
        <section class="notif-group" aria-labelledby="notif-day-{{ $date }}">
            <h2 id="notif-day-{{ $date }}" class="notif-day">
                {{ $day->equalTo($today) ? 'Hari ini' : ($day->equalTo($today->subDay()) ? 'Kemarin' : $day->translatedFormat('l, d F Y')) }}
            </h2>
            <div class="notif-list">
                @foreach($items as $notification)
                    @php([$icon, $tone] = $appearance($notification->data['title'] ?? ''))
                    <article @class(['notif-item', 'is-unread' => $notification->read_at === null])>
                        <span class="notif-icon {{ $tone }}" aria-hidden="true"><x-icon :name="$icon" size="18" /></span>
                        <div class="notif-body">
                            <div class="notif-title-row">
                                <h3>{{ $notification->data['title'] ?? 'Pemberitahuan' }}</h3>
                                @if($notification->read_at === null)<span class="notif-new">Baru</span>@endif
                                <time datetime="{{ $notification->created_at->toIso8601String() }}">{{ $notification->created_at->timezone($timezone)->format('H:i') }}</time>
                            </div>
                            <p>{{ $notification->data['message'] ?? '' }}</p>
                            @if(! empty($notification->data['url']))
                                <a href="{{ $notification->data['url'] }}" class="notif-link">Lihat rincian <x-icon name="chevron-right" size="14" /></a>
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>
        </section>
    @empty
        <section class="notif-empty">
            <span class="notif-icon is-neutral" aria-hidden="true"><x-icon name="message-square" size="22" /></span>
            <h2>Belum ada pemberitahuan</h2>
            <p>Kabar tentang setoran, pencairan, dan jadwal pengepulan akan muncul di sini.</p>
        </section>
    @endforelse

    @if($notifications->hasPages())
        <div style="margin-top: 18px;">{{ $notifications->links() }}</div>
    @endif
</div>

<style>
    .notif-header { display: flex; align-items: flex-end; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
    .notif-unread-chip { font-size: 12px; font-weight: 700; color: #173f35; background: #ecf8d2; border: 1px solid #cfe7a0; border-radius: 999px; padding: 5px 12px; }
    .notif-group { margin-top: 22px; }
    .notif-day { margin: 0 0 8px; font-size: 12px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; color: #5d6b63; }
    .notif-list { background: #ffffff; border: 1px solid #dce6df; border-radius: 16px; overflow: hidden; }
    .notif-item { display: flex; gap: 14px; padding: 16px 18px; border-top: 1px solid #edf1ed; position: relative; }
    .notif-item:first-child { border-top: 0; }
    .notif-item.is-unread { background: #f7fbf2; }
    .notif-item.is-unread::before { content: ''; position: absolute; left: 0; top: 0; bottom: 0; width: 3px; background: #9fc24a; }
    .notif-icon { flex: 0 0 38px; width: 38px; height: 38px; border-radius: 11px; display: grid; place-items: center; }
    .notif-icon.is-success { color: #1f6b4a; background: #e3f4ea; }
    .notif-icon.is-info { color: #2f5f8a; background: #e5eef7; }
    .notif-icon.is-warning { color: #8a5a12; background: #fbf0d9; }
    .notif-icon.is-danger { color: #a3412a; background: #fbe9e5; }
    .notif-icon.is-neutral { color: #5d6b63; background: #eef1ef; }
    .notif-body { flex: 1; min-width: 0; }
    .notif-title-row { display: flex; align-items: center; gap: 8px; }
    .notif-title-row h3 { margin: 0; font-size: 15px; font-weight: 700; color: #10382d; }
    .notif-title-row time { margin-left: auto; flex-shrink: 0; font-size: 12px; color: #7c8a82; }
    .notif-new { font-size: 10.5px; font-weight: 800; color: #173f35; background: #c9ec72; border-radius: 999px; padding: 1px 8px; }
    .notif-body p { margin: 4px 0 0; color: #36463e; font-size: 14px; line-height: 1.5; overflow-wrap: anywhere; }
    .notif-link { display: inline-flex; align-items: center; gap: 2px; margin-top: 8px; font-size: 13px; font-weight: 700; color: #1f6b4a; text-decoration: none; }
    .notif-link:hover, .notif-link:focus-visible { text-decoration: underline; }
    .notif-empty { margin-top: 22px; background: #ffffff; border: 1px dashed #cfdcd3; border-radius: 16px; padding: 36px 20px; text-align: center; }
    .notif-empty .notif-icon { margin: 0 auto 10px; width: 46px; height: 46px; }
    .notif-empty h2 { margin: 0; font-size: 16px; color: #10382d; }
    .notif-empty p { margin: 6px 0 0; color: #5d6b63; font-size: 14px; }
    @media (max-width: 560px) { .notif-item { padding: 14px; gap: 12px; } .notif-title-row { flex-wrap: wrap; } }
</style>
@endsection
