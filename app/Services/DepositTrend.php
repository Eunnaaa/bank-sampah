<?php

namespace App\Services;

use App\Models\TransactionItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DepositTrend
{
    /** @return Collection<string, object{day: string, amount: int|numeric-string, weight: numeric-string|null}> */
    public function lastSevenDays(Builder $transactions, CarbonImmutable $today): Collection
    {
        $start = $today->subDays(6)->startOfDay()->utc();
        $end = $today->addDay()->startOfDay()->utc();
        $weight = TransactionItem::inKilograms()
            ->whereColumn('transaction_id', 'transactions.id')
            ->selectRaw('sum(weight)');

        $deposits = $transactions->activeDeposit()
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->select('total_amount')
            ->selectRaw("cast(timezone(?, created_at at time zone 'UTC') as date) as day", [$today->timezoneName])
            ->selectSub($weight, 'weight');

        return DB::query()->fromSub($deposits, 'deposits')
            ->selectRaw('day, sum(total_amount) as amount, sum(weight) as weight')
            ->groupBy('day')->get()->keyBy('day');
    }
}
