<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class AuthorizeWithdrawalRequest extends FormRequest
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
            'amount' => 'required|integer|min:1',
            'current_pin' => 'required|digits:4',
            'withdrawal_key' => 'required|string|size:32|alpha_num:ascii',
            'channel' => 'nullable|in:tunai,transfer_bank,ewallet',
            'provider' => 'nullable|required_if:channel,transfer_bank,ewallet|string|max:50',
            'account_number' => 'nullable|required_if:channel,transfer_bank,ewallet|string|max:50',
            'account_holder' => 'nullable|required_if:channel,transfer_bank,ewallet|string|max:100',
        ];
    }

    public function messages(): array
    {
        return [
            'withdrawal_key.required' => 'Masukkan kunci pencairan Anda.',
            'withdrawal_key.size' => 'Kunci pencairan harus terdiri dari 32 karakter.',
        ];
    }
}
