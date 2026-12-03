<?php

use App\Actions\IssueWithdrawalKeyAction;
use App\Models\AuditLog;
use App\Models\CollectionSchedule;
use App\Models\Profile;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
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

Artisan::command('bank-sampah:reset-admin-password {phone}', function (): int {
    if (! $this->input->isInteractive()) {
        $this->error('Jalankan perintah secara interaktif untuk mengatur ulang kata sandi pengurus.');

        return Command::FAILURE;
    }

    $admin = Profile::whereIn('phone_number', Profile::getPhoneVariations($this->argument('phone')))->where('role', 'admin')->first();
    if (! $admin) {
        $this->error('Nomor tersebut bukan akun pengurus.');

        return Command::FAILURE;
    }

    if (! $this->confirm("Atur ulang kata sandi {$admin->full_name}? Semua sesi pengurus ini akan dikeluarkan.")) {
        return Command::FAILURE;
    }

    $validator = Validator::make([
        'password' => $this->secret('Kata sandi baru', false),
        'password_confirmation' => $this->secret('Ulangi kata sandi baru', false),
    ], [
        'password' => ['required', 'string', 'min:8', 'confirmed', 'regex:/\A[^\x00]{8,72}\z/', 'not_regex:'.Profile::PASSWORD_EDGE_SPACE_PATTERN, Rule::notIn(Profile::DEMO_PASSWORDS)],
    ], ['password.not_regex' => Profile::PASSWORD_EDGE_SPACE_MESSAGE]);

    if ($validator->fails()) {
        foreach ($validator->errors()->all() as $message) {
            $this->error($message);
        }

        return Command::FAILURE;
    }

    DB::transaction(function () use ($admin, $validator): void {
        $admin = Profile::whereKey($admin->id)->lockForUpdate()->firstOrFail();
        $admin->update(['password_hash' => Hash::make($validator->validated()['password'])]);

        AuditLog::create([
            'actor_id' => 'system:console',
            'actor_name' => 'Operator terminal',
            'tenant_id' => $admin->tenant_id,
            'action' => 'RESET_ADMIN_PASSWORD',
            'target_type' => 'profile',
            'target_id' => $admin->id,
            'details' => "Kata sandi pengurus {$admin->full_name} diatur ulang dari terminal. Semua sesinya dicabut.",
        ]);
    });

    $this->info('Kata sandi pengurus diperbarui. Minta pengurus masuk dengan kata sandi baru.');

    return Command::SUCCESS;
})->purpose('Atur ulang kata sandi pengurus yang lupa atau tidak dapat masuk');

Artisan::command('bank-sampah:add-admin', function (): int {
    if (! $this->input->isInteractive()) {
        $this->error('Jalankan perintah secara interaktif untuk menambah pengurus.');

        return Command::FAILURE;
    }

    $tenant = Tenant::where('code', $this->ask('Kode bank sampah', config('app.public_tenant_code')))->first();
    if (! $tenant) {
        $this->error('Bank sampah dengan kode tersebut tidak ditemukan.');

        return Command::FAILURE;
    }

    $validator = Validator::make([
        'full_name' => $this->ask('Nama lengkap pengurus'),
        'phone_number' => Profile::normalizePhoneNumber($this->ask('Nomor WhatsApp pengurus')),
        'house_number' => $this->ask('Nomor rumah atau blok pengurus'),
        'password' => $this->secret('Kata sandi pengurus', false),
        'password_confirmation' => $this->secret('Ulangi kata sandi pengurus', false),
    ], [
        'full_name' => ['required', 'string', 'max:255'],
        'phone_number' => ['required', 'regex:'.Profile::PHONE_PATTERN, 'unique:profiles,phone_number'],
        'house_number' => ['required', 'string', 'max:50'],
        'password' => ['required', 'string', 'min:8', 'confirmed', 'regex:/\A[^\x00]{8,72}\z/', 'not_regex:'.Profile::PASSWORD_EDGE_SPACE_PATTERN, Rule::notIn(Profile::DEMO_PASSWORDS)],
    ], ['password.not_regex' => Profile::PASSWORD_EDGE_SPACE_MESSAGE]);

    if ($validator->fails()) {
        foreach ($validator->errors()->all() as $message) {
            $this->error($message);
        }

        return Command::FAILURE;
    }

    $data = $validator->validated();
    DB::transaction(function () use ($tenant, $data): void {
        $admin = $tenant->profiles()->create([
            'full_name' => $data['full_name'],
            'phone_number' => $data['phone_number'],
            'house_number' => $data['house_number'],
            'rt' => $tenant->rt,
            'rw' => $tenant->rw,
            'role' => 'admin',
            'password_hash' => Hash::make($data['password']),
        ]);

        AuditLog::create([
            'actor_id' => 'system:console',
            'actor_name' => 'Operator terminal',
            'tenant_id' => $tenant->id,
            'action' => 'CREATE_ADMIN',
            'target_type' => 'profile',
            'target_id' => $admin->id,
            'details' => "Pengurus baru {$admin->full_name} ditambahkan dari terminal.",
        ]);
    });

    $this->info('Pengurus baru siap digunakan.');

    return Command::SUCCESS;
})->purpose('Tambahkan pengurus baru ke bank sampah yang sudah ada');

Artisan::command('bank-sampah:add-tenant', function (): int {
    if (! $this->input->isInteractive()) {
        $this->error('Jalankan perintah secara interaktif untuk menambah bank sampah.');

        return Command::FAILURE;
    }

    $code = (string) $this->ask('Kode bank sampah baru');
    if (Tenant::where('code', $code)->exists()) {
        $this->error('Kode bank sampah sudah dipakai.');

        return Command::FAILURE;
    }

    $validator = Validator::make([
        'code' => $code,
        'tenant_name' => $this->ask('Nama bank sampah'),
        'rt' => $this->ask('Nomor RT'),
        'rw' => $this->ask('Nomor RW'),
        'full_name' => $this->ask('Nama lengkap pengurus'),
        'phone_number' => Profile::normalizePhoneNumber($this->ask('Nomor WhatsApp pengurus')),
        'house_number' => $this->ask('Nomor rumah atau blok pengurus'),
        'password' => $this->secret('Kata sandi pengurus', false),
        'password_confirmation' => $this->secret('Ulangi kata sandi pengurus', false),
    ], [
        'code' => ['required', 'alpha_dash:ascii', 'max:50', 'unique:tenants,code'],
        'tenant_name' => ['required', 'string', 'max:255'],
        'rt' => ['required', 'digits_between:1,10'],
        'rw' => ['required', 'digits_between:1,10'],
        'full_name' => ['required', 'string', 'max:255'],
        'phone_number' => ['required', 'regex:'.Profile::PHONE_PATTERN, 'unique:profiles,phone_number'],
        'house_number' => ['required', 'string', 'max:50'],
        'password' => ['required', 'string', 'min:8', 'confirmed', 'regex:/\A[^\x00]{8,72}\z/', 'not_regex:'.Profile::PASSWORD_EDGE_SPACE_PATTERN, Rule::notIn(Profile::DEMO_PASSWORDS)],
    ], ['password.not_regex' => Profile::PASSWORD_EDGE_SPACE_MESSAGE]);

    if ($validator->fails()) {
        foreach ($validator->errors()->all() as $message) {
            $this->error($message);
        }

        return Command::FAILURE;
    }

    $data = $validator->validated();
    DB::transaction(function () use ($data): void {
        $tenant = Tenant::create(['code' => $data['code'], 'name' => $data['tenant_name'], 'rt' => $data['rt'], 'rw' => $data['rw']]);
        $admin = $tenant->profiles()->create([
            'full_name' => $data['full_name'], 'phone_number' => $data['phone_number'], 'house_number' => $data['house_number'],
            'rt' => $tenant->rt, 'rw' => $tenant->rw, 'role' => 'admin', 'password_hash' => Hash::make($data['password']),
        ]);

        AuditLog::create([
            'actor_id' => 'system:console', 'actor_name' => 'Operator terminal', 'tenant_id' => $tenant->id,
            'action' => 'CREATE_TENANT', 'target_type' => 'tenant', 'target_id' => $tenant->id,
            'details' => "Bank sampah {$tenant->name} dibuat dengan pengurus {$admin->full_name}.",
        ]);
    });

    $this->info('Bank sampah baru dan pengurusnya siap digunakan. Pendaftaran mandiri warga tetap mengikuti APP_PUBLIC_TENANT_CODE.');

    return Command::SUCCESS;
})->purpose('Tambahkan bank sampah RT baru beserta pengurus pertamanya');

Artisan::command('bank-sampah:issue-withdrawal-key {resident}', function (): int {
    if (! $this->input->isInteractive() || ! Str::isUuid($id = $this->argument('resident'))) {
        $this->error('Jalankan secara interaktif dengan ID nasabah yang valid.');

        return Command::FAILURE;
    }

    $resident = Profile::where('role', 'resident')->active()->whereNotNull('tenant_id')->findOrFail($id);
    if (! $this->confirm("Sudah memverifikasi identitas {$resident->full_name} secara langsung, terpisah dari pengurus yang memproses pencairan?")) {
        return Command::FAILURE;
    }

    ['key' => $key] = app(IssueWithdrawalKeyAction::class)->execute($resident->id);

    $this->line('Serahkan kunci ini langsung kepada nasabah. Kunci hanya ditampilkan sekali.');
    $this->line($key);

    return Command::SUCCESS;
})->purpose('Terbitkan kunci pencairan warga setelah verifikasi identitas');

Artisan::command('bank-sampah:prune-withdrawal-approvals', function (): void {
    Profile::where('withdrawal_approval_expires_at', '<=', now())
        ->update(['withdrawal_approval' => null, 'withdrawal_approval_expires_at' => null]);
})->purpose('Hapus persetujuan pencairan yang kedaluwarsa');

Schedule::command('bank-sampah:prune-withdrawal-approvals')->everyFiveMinutes();

Artisan::command('bank-sampah:complete-past-collection-schedules', function (): void {
    CollectionSchedule::where('status', CollectionSchedule::STATUS_SCHEDULED)
        ->whereDate('collection_date', '<', now(config('app.business_timezone'))->toDateString())
        ->chunkById(200, function (Collection $schedules): void {
            DB::transaction(function () use ($schedules): void {
                foreach ($schedules as $schedule) {
                    $schedule->update(['status' => CollectionSchedule::STATUS_DONE]);
                    AuditLog::create([
                        'actor_id' => 'system:scheduler', 'actor_name' => 'Penjadwal sistem', 'tenant_id' => $schedule->tenant_id,
                        'action' => 'COMPLETE_COLLECTION_SCHEDULE', 'target_type' => 'collection_schedule', 'target_id' => $schedule->id,
                        'details' => "Jadwal pengepulan otomatis ditandai selesai: {$schedule->title}, {$schedule->collection_date->translatedFormat('d M Y')}",
                    ]);
                }
            });
        });
})->purpose('Tandai jadwal pengepulan yang tanggalnya sudah lewat sebagai selesai');

Schedule::command('bank-sampah:complete-past-collection-schedules')->dailyAt('00:05')->timezone(config('app.business_timezone'));
