@extends('errors.layout')

@section('code', '429')
@section('title', 'Terlalu banyak percobaan')
@section('message', 'Percobaan dari perangkat atau akun ini dibatasi sementara. Tunggu sekitar satu menit, lalu coba lagi.')

@section('action')
    <a class="primary-button" href="{{ url()->previous() }}">Kembali ke halaman sebelumnya</a>
@endsection
