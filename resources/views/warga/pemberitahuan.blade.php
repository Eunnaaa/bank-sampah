@extends('layouts.warga', ['title' => 'Pemberitahuan · Si-BankSampah'])

@section('warga_content')
<div class="warga-profil-wrap">
    <div class="warga-page-header">
        <div>
            <span class="section-label">PEMBERITAHUAN</span>
            <h1>Pemberitahuan</h1>
            <p>Kabar terbaru tentang setoran dan pencairan Anda.</p>
        </div>
    </div>
    <section class="warga-profile-card" aria-label="Daftar pemberitahuan" style="background: #ffffff; border: 1px solid #dce6df; border-radius: 18px; padding: 22px; margin-top: 20px;">
        @forelse($notifications as $notification)
            <article style="padding: 12px 0; border-top: 1px solid #e5e9e5; {{ $notification->read_at ? '' : 'background: #f3faf1;' }}">
                <strong style="color: #10382d;">{{ $notification->data['title'] ?? 'Pemberitahuan' }}</strong>
                <small style="color: #5d6b63; margin-left: 6px;">{{ $notification->created_at->timezone(config('app.business_timezone'))->translatedFormat('d M Y, H:i') }}</small>
                <p style="margin: 4px 0 0;">{{ $notification->data['message'] ?? '' }}</p>
                @if(! empty($notification->data['url']))
                    <a href="{{ $notification->data['url'] }}" style="font-size: 0.85rem; color: #173f35; font-weight: 600;">Lihat rincian</a>
                @endif
            </article>
        @empty
            <p style="margin: 0; color: #5d6b63;">Belum ada pemberitahuan.</p>
        @endforelse
    </section>
</div>
@endsection
