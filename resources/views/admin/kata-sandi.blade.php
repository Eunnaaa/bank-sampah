@extends('layouts.admin', ['title' => 'Ganti Kata Sandi · Si-BankSampah'])

@section('admin_content')
    <div class="page-header">
        <div>
            <h1>Ganti Kata Sandi</h1>
            <p>Kata sandi ini dipakai {{ auth()->user()->full_name }} untuk masuk ke panel pengurus. Setelah diganti, perangkat lain yang masih masuk dengan akun ini akan dikeluarkan.</p>
        </div>
    </div>

    <section class="table-card" style="padding: 20px; max-width: 520px;" x-data="{ showPasswords: false }">
        <form action="{{ route('admin.password.update') }}" method="POST" class="calc-form">
            @csrf
            @method('PUT')
            <div class="calc-field">
                <label for="current_password">Kata sandi saat ini</label>
                <input id="current_password" name="current_password" :type="showPasswords ? 'text' : 'password'" type="password" class="calc-input" autocomplete="current-password" required @error('current_password') aria-invalid="true" @enderror>
            </div>
            <div class="calc-field">
                <label for="password">Kata sandi baru</label>
                <input id="password" name="password" :type="showPasswords ? 'text' : 'password'" type="password" class="calc-input" autocomplete="new-password" minlength="8" maxlength="72" aria-describedby="password-hint" required @error('password') aria-invalid="true" @enderror>
                <p id="password-hint" style="margin: 6px 0 0; color: #64748b; font-size: 13px;">Minimal 8 karakter dan berbeda dari kata sandi saat ini.</p>
            </div>
            <div class="calc-field">
                <label for="password_confirmation">Ulangi kata sandi baru</label>
                <input id="password_confirmation" name="password_confirmation" :type="showPasswords ? 'text' : 'password'" type="password" class="calc-input" autocomplete="new-password" minlength="8" maxlength="72" required>
            </div>
            <div style="display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap;">
                <button type="button" class="secondary-button" :aria-pressed="showPasswords ? 'true' : 'false'" aria-pressed="false" @click="showPasswords = ! showPasswords">Tampilkan kata sandi</button>
                <button type="submit" class="primary-button">Simpan Kata Sandi Baru</button>
            </div>
        </form>
    </section>
@endsection
