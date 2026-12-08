<?php

namespace App\Services;

use App\Models\Profile;
use App\Models\Tenant;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;

class WithdrawalLimitService
{
    /**
     * Alasan penolakan jika nominal melanggar aturan pencairan RT, atau null jika diperbolehkan.
     * Pencairan seluruh sisa saldo selalu boleh di bawah minimum agar warga tetap bisa mengosongkan saldonya.
     * Minimum transfer tidak punya pengecualian itu karena sisa saldo kecil tetap bisa dicairkan tunai.
     */
    public function violation(Tenant $tenant, Profile $resident, int $amount, string $channel = 'tunai'): ?string
    {
        if ($resident->savings_type === 'eid' && ($eidError = $this->eidWindowViolation($tenant))) {
            return $eidError;
        }

        $transferMinimum = $tenant->withdrawal_transfer_min_amount;
        if ($channel === 'transfer_bank' && $transferMinimum !== null && $amount < $transferMinimum) {
            return 'Pencairan lewat transfer minimal Rp '.self::rupiah($transferMinimum).'. Nominal yang lebih kecil dapat dicairkan tunai di Pos RT.';
        }

        $minimum = $tenant->withdrawal_min_amount;
        if ($minimum !== null && $amount < $minimum && $amount !== (int) $resident->balance) {
            return 'Nominal pencairan minimal Rp '.self::rupiah($minimum).', kecuali untuk mencairkan seluruh sisa saldo.';
        }

        $remaining = $this->remainingToday($tenant, $resident);
        if ($remaining !== null && $amount > $remaining) {
            return 'Pencairan dibatasi Rp '.self::rupiah($tenant->withdrawal_daily_limit).' per warga per hari. Sisa batas hari ini Rp '.self::rupiah($remaining).'.';
        }

        return null;
    }

    /**
     * Sisa batas harian warga menurut hari WIB. Pencairan yang ditahan dan yang sudah disalurkan ikut dihitung,
     * kecuali pencairan yang sudah dikoreksi.
     */
    public function remainingToday(Tenant $tenant, Profile $resident): ?int
    {
        if ($tenant->withdrawal_daily_limit === null) {
            return null;
        }

        $start = now(config('app.business_timezone'))->startOfDay();
        $usedToday = (int) $resident->transactions()->where('type', 'withdrawal')->whereNull('reversal_of_id')->doesntHave('reversal')
            ->where(fn (Builder $query): Builder => $query->whereNull('payout_channel')->orWhere('payout_channel', '!=', 'sedekah'))
            ->where(fn (Builder $query): Builder => $query->whereNull('payout_status')
                ->orWhereIn('payout_status', [Transaction::PAYOUT_PENDING, Transaction::PAYOUT_PAID]))
            ->whereRaw('coalesce(payout_approved_at, created_at) >= ? and coalesce(payout_approved_at, created_at) < ?', [$start->copy()->utc(), $start->copy()->addDay()->utc()])
            ->sum('total_amount');

        return max(0, $tenant->withdrawal_daily_limit - $usedToday);
    }

    /**
     * Tabungan Hari Raya hanya boleh dicairkan di dalam periode yang dibuka pengurus (hari WIB).
     */
    public function eidWindowViolation(Tenant $tenant): ?string
    {
        if ($tenant->eid_withdrawal_opens_on === null || $tenant->eid_withdrawal_closes_on === null) {
            return 'Tabungan Hari Raya belum dibuka untuk dicairkan. Pengurus RT akan mengumumkan periodenya.';
        }

        $today = now(config('app.business_timezone'))->toDateString();
        if ($today < $tenant->eid_withdrawal_opens_on->toDateString() || $today > $tenant->eid_withdrawal_closes_on->toDateString()) {
            return 'Tabungan Hari Raya hanya dapat dicairkan pada '.$tenant->eid_withdrawal_opens_on->translatedFormat('d M Y')
                .' s.d. '.$tenant->eid_withdrawal_closes_on->translatedFormat('d M Y').'.';
        }

        return null;
    }

    private static function rupiah(int $amount): string
    {
        return number_format($amount, 0, ',', '.');
    }
}
