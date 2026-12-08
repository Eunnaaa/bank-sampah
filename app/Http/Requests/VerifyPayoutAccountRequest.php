<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class VerifyPayoutAccountRequest extends FormRequest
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
            'officer_password' => ['required', 'string', 'max:255', 'current_password'],
            'identity_verified' => ['accepted'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'officer_password.required' => 'Masukkan kata sandi Anda untuk memverifikasi rekening.',
            'officer_password.current_password' => 'Kata sandi Anda tidak sesuai.',
            'identity_verified.accepted' => 'Pastikan identitas warga dan buku tabungannya sudah diperiksa secara langsung.',
        ];
    }
}
