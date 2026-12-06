<?php

namespace Tests;

use App\Models\Profile;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Hash;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected const WITHDRAWAL_KEY = 'abcDEF123abcDEF123abcDEF12345678';

    protected function issueWithdrawalKey(Profile $resident): void
    {
        $resident->forceFill(['withdrawal_key_hash' => Hash::make(self::WITHDRAWAL_KEY)])->save();
    }

    protected function approveWithdrawal(Profile $resident, int $amount): string
    {
        $code = 'APPROVAL1234';
        $resident->withdrawal_approval = [
            'code_hash' => hash('sha256', $code), 'amount' => $amount,
            'approved_at' => now()->toIso8601String(), 'expires_at' => now()->addMinutes(10)->toIso8601String(),
        ];
        $resident->save();

        return $code;
    }

    protected function approvedCashWithdrawal(Profile $resident, int $amount): Transaction
    {
        $resident->decrement('balance', $amount);

        return $resident->transactions()->create([
            'type' => 'withdrawal', 'total_amount' => $amount, 'balance_after' => $resident->balance,
            'payout_status' => Transaction::PAYOUT_PENDING, 'payout_channel' => 'tunai',
            'payout_approved_at' => now(), 'resident_approved_at' => now(),
        ]);
    }

    protected function beforeRefreshingDatabase(): void
    {
        $connection = config('database.default');
        $database = config("database.connections.{$connection}.database");

        if ($database !== 'bank_sampah_testing' && ! ($connection === 'sqlite' && $database === ':memory:')) {
            throw new \RuntimeException('Tests require an isolated bank_sampah_testing database.');
        }
    }
}
