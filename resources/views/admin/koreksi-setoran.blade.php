@extends('layouts.admin')

@section('admin_content')
    <div class="page-header">
        <div>
            <h1>Koreksi Setoran</h1>
            <p>{{ $deposit->resident->full_name }} · {{ $deposit->posted_at->timezone(config('app.business_timezone'))->translatedFormat('d M Y, H:i') }}</p>
        </div>
        <a href="{{ route('admin.reports.index', ['type' => 'deposit']) }}" class="secondary-button">Kembali ke Laporan</a>
    </div>
    <section class="table-card" style="padding: 20px;">
        <h2>Setoran Asal</h2>
        <p>ID {{ $deposit->id }} · Rp {{ number_format($deposit->total_amount, 0, ',', '.') }}</p>
        <ul>
            @foreach($deposit->items as $item)
                <li>{{ $item->category->name }} · {{ $item->weight }} {{ $item->category->unit }}</li>
            @endforeach
        </ul>
        @if($deposit->reversal)
            <h2>Koreksi Tercatat</h2>
            <p>ID {{ $deposit->reversal->id }}</p>
            <p>{{ $deposit->reversal->notes }}</p>
            <p>Saldo setelah koreksi Rp {{ number_format($deposit->reversal->balance_after, 0, ',', '.') }}</p>
        @else
            <x-reversal-form :action="route('admin.deposits.reversal.store', $deposit)" label="Balik Setoran">
                <p>Saldo warga dan stok akan dikurangi sebesar setoran asal. Sistem akan memeriksa saldo tersedia dan penggunaan stok sebelum menyimpan koreksi.</p>
            </x-reversal-form>
        @endif
    </section>
@endsection
