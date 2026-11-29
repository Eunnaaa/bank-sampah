<?php

use App\Models\AuditLog;
use App\Models\Profile;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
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
        'phone_number' => ['required', 'regex:'.Profile::PHONE_PATTERN, 'unique:profiles,phone_number'],
        'house_number' => ['required', 'string', 'max:50'],
        'password' => ['required', 'string', 'min:8', 'confirmed', 'regex:/\A[^\x00]{8,72}\z/', Rule::notIn(Profile::DEMO_PASSWORDS)],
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

Artisan::command('bank-sampah:issue-withdrawal-key {resident}', function (): int {
    if (! $this->input->isInteractive() || ! Str::isUuid($id = $this->argument('resident'))) {
        $this->error('Jalankan secara interaktif dengan ID nasabah yang valid.');

        return Command::FAILURE;
    }

    $resident = Profile::where('role', 'resident')->active()->whereNotNull('tenant_id')->findOrFail($id);
    if (! $this->confirm("Sudah memverifikasi identitas {$resident->full_name} secara langsung, terpisah dari pengurus yang memproses pencairan?")) {
        return Command::FAILURE;
    }

    $key = Str::random(32);
    DB::transaction(function () use ($resident, $key): void {
        $resident = Profile::where('role', 'resident')->active()->lockForUpdate()->findOrFail($resident->id);
        $resident->forceFill(['withdrawal_key_hash' => Hash::make($key)])->save();

        AuditLog::create([
            'actor_id' => 'system:console',
            'actor_name' => 'Operator terminal',
            'tenant_id' => $resident->tenant_id,
            'action' => 'ISSUE_WITHDRAWAL_KEY',
            'target_type' => 'profile',
            'target_id' => $resident->id,
            'details' => 'Kunci pencairan diterbitkan setelah verifikasi identitas.',
        ]);
    });

    $this->line('Serahkan kunci ini langsung kepada nasabah. Kunci hanya ditampilkan sekali.');
    $this->line($key);

    return Command::SUCCESS;
})->purpose('Terbitkan kunci pencairan warga setelah verifikasi identitas');

Artisan::command('bank-sampah:prune-withdrawal-approvals', function (): void {
    Profile::where('withdrawal_approval_expires_at', '<=', now())
        ->update(['withdrawal_approval' => null, 'withdrawal_approval_expires_at' => null]);
})->purpose('Hapus persetujuan pencairan yang kedaluwarsa');

Schedule::command('bank-sampah:prune-withdrawal-approvals')->everyFiveMinutes();
