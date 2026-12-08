<?php

namespace App\Http\Requests;

use App\Models\CollectionSchedule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CollectionScheduleRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:100'],
            'collection_date' => ['required', 'date_format:Y-m-d', ...$this->keepsExistingDate() ? [] : ['after_or_equal:'.now(config('app.business_timezone'))->toDateString()]],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i', 'after:start_time'],
            'location' => ['required', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(array_keys(CollectionSchedule::STATUSES))],
            'officer_id' => ['nullable', 'uuid', Rule::exists('profiles', 'id')->where(fn (Builder $query): Builder => $query
                ->where('tenant_id', $this->user()->tenant_id)->whereIn('role', ['admin', 'officer'])->whereNull('deactivated_at'))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'title.required' => 'Isi nama kegiatan pengepulan.',
            'collection_date.required' => 'Pilih tanggal pengepulan.',
            'collection_date.after_or_equal' => 'Tanggal pengepulan tidak boleh sebelum hari ini.',
            'start_time.required' => 'Isi jam mulai.',
            'end_time.after' => 'Jam selesai harus setelah jam mulai.',
            'location.required' => 'Isi lokasi pengepulan.',
            'officer_id.uuid' => 'Pilih petugas aktif dari RT Anda.',
            'officer_id.exists' => 'Pilih petugas aktif dari RT Anda.',
        ];
    }

    /**
     * Jadwal lama yang tanggalnya tidak diubah tetap boleh disimpan, misalnya untuk menandainya selesai.
     */
    private function keepsExistingDate(): bool
    {
        $id = $this->route('id');

        return is_string($id) && $this->user() !== null
            && CollectionSchedule::forTenant($this->user()->tenant_id)->whereKey($id)->whereDate('collection_date', (string) $this->input('collection_date'))->exists();
    }
}
