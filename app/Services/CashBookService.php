<?php

namespace App\Services;

use App\Models\CashEntry;
use App\Models\OfftakerSale;
use App\Models\Profile;
use App\Models\Transaction;

class CashBookService
{
    /**
     * Posisi kas RT. Kas fisik naik dari penjualan dan pemasukan manual, turun karena pencairan yang disalurkan dan biaya.
     * Sedekah tidak memindahkan uang fisik, hanya mengubah saldo titipan warga menjadi dana bebas RT.
     *
     * @return array{sales: int, income: int, paid_out: int, expenses: int, cash: int, available: int, liabilities: int, free: int, donations: int}
     */
    public function summary(string $tenantId): array
    {
        $sales = (int) OfftakerSale::forTenant($tenantId)->sum('total_revenue');
        $entries = CashEntry::forTenant($tenantId)->toBase()
            ->selectRaw('sum(case when direction = ? then amount end) as income', [CashEntry::INCOME])
            ->selectRaw('sum(case when direction = ? then amount end) as expenses', [CashEntry::EXPENSE])
            ->first();
        $withdrawals = Transaction::forTenant($tenantId)->where('type', 'withdrawal')->posted()->toBase()
            ->selectRaw("sum(case when payout_channel = 'sedekah' then total_amount end) as donations")
            ->selectRaw("sum(case when payout_channel is null or payout_channel <> 'sedekah' then total_amount end) as paid_out")
            ->first();
        $income = (int) $entries->income;
        $expenses = (int) $entries->expenses;
        $paidOut = (int) $withdrawals->paid_out;
        $donations = (int) $withdrawals->donations;
        $reserved = (int) Transaction::forTenant($tenantId)->pendingPayout()->sum('total_amount');
        $liabilities = (int) Profile::forTenant($tenantId)->where('role', 'resident')->sum('balance') + $reserved;
        $cash = $sales + $income - $paidOut - $expenses;

        return [
            'sales' => $sales, 'income' => $income, 'paid_out' => $paidOut, 'expenses' => $expenses,
            'cash' => $cash, 'available' => $cash - $reserved, 'liabilities' => $liabilities, 'free' => $cash - $liabilities, 'donations' => $donations,
        ];
    }
}
