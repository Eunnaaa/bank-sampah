<?php

namespace App\Services;

use App\Models\Profile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class PinLockout
{
    /**
     * Wrong PINs allowed per window, keyed by the window length in seconds.
     *
     * @var array<int, int>
     */
    private const LIMITS = [900 => 5, 86400 => 20];

    /**
     * Check a PIN, counting wrong guesses and refusing every guess while the account is locked.
     */
    public function verify(Profile $resident, string $pin): bool
    {
        if (! $resident->pin_hash || $this->isLocked($resident)) {
            return false;
        }

        if (Hash::check($pin, $resident->pin_hash)) {
            $this->clear($resident);

            return true;
        }

        foreach (array_keys(self::LIMITS) as $seconds) {
            RateLimiter::hit($this->key($resident, $seconds), $seconds);
        }

        return false;
    }

    public function isLocked(Profile $resident): bool
    {
        return $this->secondsUntilUnlocked($resident) > 0;
    }

    public function lockMessage(Profile $resident): ?string
    {
        $seconds = $this->secondsUntilUnlocked($resident);
        if ($seconds === 0) {
            return null;
        }

        $wait = $seconds >= 3600 ? ceil($seconds / 3600).' jam' : ceil($seconds / 60).' menit';

        return "PIN dikunci sementara karena beberapa kali salah. Coba lagi dalam {$wait} atau hubungi pengurus RT.";
    }

    public function clear(Profile $resident): void
    {
        foreach (array_keys(self::LIMITS) as $seconds) {
            RateLimiter::clear($this->key($resident, $seconds));
        }
    }

    private function secondsUntilUnlocked(Profile $resident): int
    {
        $longest = 0;
        foreach (self::LIMITS as $seconds => $attempts) {
            $key = $this->key($resident, $seconds);
            if (RateLimiter::tooManyAttempts($key, $attempts)) {
                $longest = max($longest, RateLimiter::availableIn($key));
            }
        }

        return $longest;
    }

    private function key(Profile $resident, int $seconds): string
    {
        return "pin-failures:{$seconds}:{$resident->id}";
    }
}
