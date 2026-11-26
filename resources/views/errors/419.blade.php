@extends('errors.layout')

@section('code', '419')
@section('title', 'Sesi berakhir')
@section('message', 'Halaman ini terlalu lama terbuka sehingga formulirnya tidak berlaku lagi. Buka kembali halaman sebelumnya, lalu kirim ulang.')

@section('action')
    <a class="primary-button" href="{{ url()->previous() }}">Buka kembali halaman sebelumnya</a>
@endsection
