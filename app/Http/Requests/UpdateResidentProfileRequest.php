<?php

namespace App\Http\Requests;

use App\Models\Profile;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateResidentProfileRequest extends FormRequest
{
    protected $errorBag = 'profile';

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'phone_number' => Profile::normalizePhoneNumber((string) $this->input('phone_number')),
        ]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $resident = $this->resident();

        return [
            'full_name' => ['required', 'string', 'max:255'],
            'phone_number' => ['required', 'string', 'regex:'.Profile::PHONE_PATTERN, Rule::unique('profiles', 'phone_number')->ignore($resident->id)],
            'house_number' => ['required', 'string', 'max:50'],
            'current_pin' => [Rule::requiredIf($this->input('phone_number') !== $resident->phone_number), 'nullable', 'digits:4'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'full_name.required' => 'Nama lengkap wajib diisi.',
            'full_name.max' => 'Nama lengkap maksimal 255 karakter.',
            'phone_number.required' => 'Nomor WhatsApp wajib diisi.',
            'phone_number.regex' => Profile::PHONE_PATTERN_MESSAGE,
            'phone_number.unique' => 'Nomor WhatsApp sudah terdaftar di akun lain.',
            'house_number.required' => 'Nomor rumah atau blok wajib diisi.',
            'house_number.max' => 'Nomor rumah atau blok maksimal 50 karakter.',
            'current_pin.required' => 'Masukkan PIN Anda untuk mengganti nomor WhatsApp.',
            'current_pin.digits' => 'PIN harus terdiri dari 4 digit angka.',
        ];
    }

    public function resident(): Profile
    {
        return $this->attributes->get('resident');
    }
}
