<?php

namespace App\Services;

use App\Models\CashEntry;
use App\Models\OfftakerSale;
use App\Models\Profile;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;

class CashBookService
{
    /**
     * Posisi kas RT. Kas fisik naik dari penjualan dan pemasukan manual, turun karena pencairan yang disalurkan dan biaya.
     * Sedekah tidak memindahkan uang fisik, hanya mengubah saldo titipan warga menjadi dana bebas RT.
     *
     * @return array{sales: int, income: int, paid_out: int, expenses: int, cash: int, liabilities: int, free: int, donations: int}
     */
    public function summary(string $tenantId): array
    {
        $withdrawals = fn (): Builder => Transaction::forTenant($tenantId)->where('type', 'withdrawal')->posted();
        $entries = fn (string $direction): int => (int) CashEntry::forTenant($tenantId)->where('direction', $direction)->sum('amount');

        $sales = (int) OfftakerSale::forTenant($tenantId)->sum('total_revenue');
        $income = $entries(CashEntry::INCOME);
        $expenses = $entries(CashEntry::EXPENSE);
        $paidOut = (int) $withdrawals()->where(fn (Builder $query): Builder => $query->whereNull('payout_channel')->orWhere('payout_channel', '!=', 'sedekah'))->sum('total_amount');
        $donations = (int) $withdrawals()->where('payout_channel', 'sedekah')->sum('total_amount');
        $liabilities = (int) Profile::forTenant($tenantId)->where('role', 'resident')->sum('balance')
            + (int) Transaction::forTenant($tenantId)->pendingPayout()->sum('total_amount');
        $cash = $sales + $income - $paidOut - $expenses;

        return [
            'sales' => $sales, 'income' => $income, 'paid_out' => $paidOut, 'expenses' => $expenses,
            'cash' => $cash, 'liabilities' => $liabilities, 'free' => $cash - $liabilities, 'donations' => $donations,
        ];
    }
}
