<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

class StrongPin implements ValidationRule
{
    /**
     * PIN paling umum dari analisis kebocoran data (DataGenetics) dan pola
     * papan ketik. Sebagian besar sudah tercakup oleh pemeriksaan angka
     * berulang/berurutan, tetapi didaftarkan eksplisit agar niatnya jelas.
     */
    private const COMMON_PINS = [
        '1234', '1111', '0000', '1212', '7777', '1004', '2000', '4444',
        '2222', '6969', '9999', '3333', '5555', '6666', '1122', '1313',
        '8888', '4321', '2001', '1010', '2580',
    ];

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $pin = (string) $value;

        if (! preg_match('/^\d{4}$/', $pin)) {
            return;
        }

        if (in_array($pin, self::COMMON_PINS, true) || $this->isRepeatedDigit($pin) || $this->isSequential($pin)) {
            $fail('PIN terlalu mudah ditebak. Hindari angka berulang, berurutan, atau kombinasi yang umum dipakai.');
        }
    }

    private function isRepeatedDigit(string $pin): bool
    {
        return strlen(count_chars($pin, 3)) === 1;
    }

    private function isSequential(string $pin): bool
    {
        $digits = array_map('intval', str_split($pin));
        $ascending = true;
        $descending = true;

        foreach (range(0, 2) as $index) {
            if ($digits[$index + 1] !== ($digits[$index] + 1) % 10) {
                $ascending = false;
            }
            if ($digits[$index + 1] !== ($digits[$index] + 9) % 10) {
                $descending = false;
            }
        }

        return $ascending || $descending;
    }
}
