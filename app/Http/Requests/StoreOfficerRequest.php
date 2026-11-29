<?php

namespace App\Http\Requests;

use App\Models\Profile;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOfficerRequest extends FormRequest
{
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
        if ($this->has('phone_number')) {
            $this->merge([
                'phone_number' => Profile::normalizePhoneNumber((string) $this->input('phone_number')),
            ]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'full_name' => 'required|string|max:255',
            'phone_number' => ['required', 'string', 'regex:'.Profile::PHONE_PATTERN, 'unique:profiles,phone_number'],
            'house_number' => 'required|string|max:50',
            'rt' => 'nullable|string|max:10',
            'rw' => 'nullable|string|max:10',
            'password' => ['required', 'string', 'min:8', 'max:72', 'not_regex:'.Profile::PASSWORD_EDGE_SPACE_PATTERN, Rule::notIn(Profile::DEMO_PASSWORDS)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone_number.regex' => Profile::PHONE_PATTERN_MESSAGE,
            'password.not_regex' => Profile::PASSWORD_EDGE_SPACE_MESSAGE,
            'password.not_in' => 'Kata sandi contoh bawaan tidak boleh dipakai.',
        ];
    }
}
