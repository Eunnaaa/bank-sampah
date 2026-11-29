<?php

namespace Tests\Feature;

use App\Models\Profile;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class IndonesianValidationMessagesTest extends TestCase
{
    #[TestWith(['/admin/kategori', 'name', 'Nama wajib diisi.'], 'category')]
    #[TestWith(['/admin/warga', 'full_name', 'Nama lengkap wajib diisi.'], 'resident')]
    #[TestWith(['/admin/setoran/00000000-0000-4000-8000-000000000000/koreksi', 'reason', 'Alasan wajib diisi.'], 'deposit correction')]
    public function test_form_without_custom_messages_reports_errors_in_indonesian(string $uri, string $field, string $message): void
    {
        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())
            ->post($uri, ['request_id' => (string) Str::uuid()])
            ->assertSessionHasErrors([$field => $message]);
    }

    public function test_weighing_json_error_summary_is_in_indonesian(): void
    {
        $this->actingAs(Profile::where('role', 'officer')->firstOrFail())
            ->postJson('/admin/timbang', [])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Nasabah wajib diisi. (dan 2 kesalahan lainnya)')
            ->assertJsonValidationErrors(['items' => 'Daftar sampah wajib diisi.']);
    }
}
