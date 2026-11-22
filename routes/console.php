<?php

use App\Models\Profile;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('key:ensure', function (): int {
    if (filled(config('app.key'))) {
        return Command::SUCCESS;
    }

    if (app()->configurationIsCached()) {
        $this->error('Konfigurasi tersimpan tanpa APP_KEY. Bersihkan cache konfigurasi sebelum menjalankan setup.');

        return Command::FAILURE;
    }

    $this->call('key:generate');

    return filled(config('app.key')) ? Command::SUCCESS : Command::FAILURE;
})->purpose('Buat kunci aplikasi untuk instalasi baru');

Artisan::command('bank-sampah:init', function (): int {
    $code = config('app.public_tenant_code');
    $tenant = Tenant::where('code', $code)->first();
    if ($tenant?->profiles()->where('role', 'admin')->exists()) {
        $this->info('Bank sampah sudah memiliki pengurus.');

        return Command::SUCCESS;
    }

    if (! $this->input->isInteractive()) {
        $this->error('Jalankan perintah secara interaktif untuk menyiapkan akun pengurus.');

        return Command::FAILURE;
    }

    $validator = Validator::make([
        'code' => $code,
        'tenant_name' => $tenant?->name ?? $this->ask('Nama bank sampah'),
        'rt' => $tenant?->rt ?? $this->ask('Nomor RT'),
        'rw' => $tenant?->rw ?? $this->ask('Nomor RW'),
        'full_name' => $this->ask('Nama lengkap pengurus'),
        'phone_number' => Profile::normalizePhoneNumber($this->ask('Nomor WhatsApp pengurus')),
        'house_number' => $this->ask('Nomor rumah atau blok pengurus'),
        'password' => $this->secret('Kata sandi pengurus', false),
        'password_confirmation' => $this->secret('Ulangi kata sandi pengurus', false),
    ], [
        'code' => ['required', 'alpha_dash:ascii', 'max:50'],
        'tenant_name' => ['required', 'string', 'max:255'],
        'rt' => ['required', 'digits_between:1,10'],
        'rw' => ['required', 'digits_between:1,10'],
        'full_name' => ['required', 'string', 'max:255'],
        'phone_number' => ['required', 'regex:/^0[0-9]{7,15}$/', 'unique:profiles,phone_number'],
        'house_number' => ['required', 'string', 'max:50'],
        'password' => ['required', 'string', 'min:12', 'confirmed', 'regex:/\A[^\x00]{12,72}\z/', Rule::notIn(['admin123456', 'petugas123456'])],
    ]);

    if ($validator->fails()) {
        foreach ($validator->errors()->all() as $message) {
            $this->error($message);
        }

        return Command::FAILURE;
    }

    $data = $validator->validated();
    if (trim($data['password']) !== $data['password']) {
        $this->error('Kata sandi tidak boleh diawali atau diakhiri spasi.');

        return Command::FAILURE;
    }

    $created = DB::transaction(function () use ($data): bool {
        $tenant = Tenant::firstOrCreate(['code' => $data['code']], [
            'name' => $data['tenant_name'], 'rt' => $data['rt'], 'rw' => $data['rw'],
        ]);
        $tenant = Tenant::query()->lockForUpdate()->findOrFail($tenant->id);

        if ($tenant->profiles()->where('role', 'admin')->exists()) {
            return false;
        }

        $tenant->profiles()->create([
            'full_name' => $data['full_name'],
            'phone_number' => $data['phone_number'],
            'house_number' => $data['house_number'],
            'rt' => $tenant->rt,
            'rw' => $tenant->rw,
            'role' => 'admin',
            'password_hash' => Hash::make($data['password']),
        ]);

        return true;
    });

    $this->info($created ? 'Bank sampah dan akun pengurus siap digunakan.' : 'Bank sampah sudah memiliki pengurus.');

    return Command::SUCCESS;
})->purpose('Siapkan pengurus pertama untuk bank sampah yang dikonfigurasi');
