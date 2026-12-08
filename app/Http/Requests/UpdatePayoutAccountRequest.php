<?php

namespace App\Http\Requests;

use App\Services\DisbursementService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePayoutAccountRequest extends FormRequest
{
    /**
     * Pesan galat tampil di kartu rekening, terpisah dari formulir pencairan.
     *
     * @var string
     */
    protected $errorBag = 'payoutAccount';

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Nomor rekening sering disalin dengan spasi atau tanda hubung dari buku tabungan.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($number = $this->input('payout_account_number'))) {
            $this->merge(['payout_account_number' => preg_replace('/[\s-]+/', '', $number)]);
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
            'payout_bank' => ['required', 'string', Rule::in(array_keys(DisbursementService::BANKS))],
            'payout_account_number' => ['required', 'string', 'regex:/\A[0-9]{6,20}\z/'],
            'payout_account_holder' => ['required', 'string', 'max:100'],
            'current_pin' => ['required', 'digits:4'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'payout_bank.required' => 'Pilih bank tujuan.',
            'payout_bank.in' => 'Pilih bank dari daftar yang tersedia.',
            'payout_account_number.required' => 'Isi nomor rekening.',
            'payout_account_number.regex' => 'Nomor rekening harus 6 sampai 20 digit angka.',
            'payout_account_holder.required' => 'Isi nama pemilik rekening sesuai buku tabungan.',
            'payout_account_holder.max' => 'Nama pemilik rekening maksimal 100 karakter.',
            'current_pin.required' => 'Masukkan PIN Anda.',
            'current_pin.digits' => 'PIN harus terdiri dari 4 digit angka.',
        ];
    }
}
