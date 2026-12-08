<?php

namespace App\Services;

use App\Models\CashEntry;
use App\Models\OfftakerSale;
use App\Models\OfftakerSaleItem;
use App\Models\Profile;
use App\Models\StockAdjustment;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\TransactionItem;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class AccountingWorkbook
{
    public function __construct(
        private XlsxWorkbook $workbook,
        private CashBookService $cashBook,
        private InventoryService $inventory,
    ) {}

    public function export(Tenant $tenant): string
    {
        return DB::transaction(function () use ($tenant): string {
            if (DB::transactionLevel() === 1) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            }

            return $this->write($tenant);
        });
    }

    private function write(Tenant $tenant): string
    {
        $unit = $tenant->id;
        $cash = $this->cashBook->summary($unit);
        $stock = $this->inventory->getInventorySummary($unit);
        $sales = OfftakerSale::forTenant($unit);
        $grossProfit = (int) (clone $sales)->sum('gross_profit');
        $shrinkage = (int) $stock->sum('shrinkage_value');
        $ledger = Transaction::forTenant($unit);
        $deposits = (clone $ledger)->where('type', 'deposit')->posted();

        return $this->workbook->write(resource_path('pembukuan.xlsx'), [
            'Ringkasan' => [
                ['Unit bank sampah', $tenant->name, $tenant->code],
                ['Periode', 'Semua riwayat', null],
                ['Diekspor pada', now(config('app.business_timezone'))->format('d/m/Y H:i').' WIB', null],
                ['Setoran bersih', (int) (clone $deposits)->sum('total_amount'), 'Termasuk koreksi setoran'],
                ['Pencairan tercatat', $cash['paid_out'], 'Setelah koreksi, di luar sedekah'],
                ['Sedekah dari saldo warga', $cash['donations'], 'Tidak menambah kas fisik'],
                ['Pendapatan penjualan', $cash['sales'], 'Setelah koreksi penjualan'],
                ['Modal penjualan', (int) (clone $sales)->sum('total_cost'), null],
                ['Laba kotor penjualan', $grossProfit, 'Sebelum susut dan biaya operasional'],
                ['Pemasukan manual', $cash['income'], null],
                ['Pengeluaran manual', $cash['expenses'], null],
                ['Kas fisik tercatat', $cash['cash'], 'Penjualan + pemasukan manual − pencairan − pengeluaran'],
                ['Kas dicadangkan', $cash['cash'] - $cash['available'], 'Pencairan yang menunggu penyaluran'],
                ['Kas tersedia', $cash['available'], 'Kas fisik dikurangi cadangan pencairan'],
                ['Total titipan warga', $cash['liabilities'], 'Saldo tersedia warga + saldo ditahan'],
                ['Dana bebas RT', $cash['free'], 'Kas fisik dikurangi total titipan warga'],
                ['Nilai persediaan', (int) $stock->sum('stock_value'), 'Modal sisa stok, dinilai dengan harga beli saat ditimbang (FIFO)'],
                ['Susut stok opname', $shrinkage, 'Modal stok yang hilang saat opname'],
                ['Laba setelah susut', $grossProfit - $shrinkage, 'Laba kotor penjualan dikurangi susut, sebelum biaya operasional'],
            ],
            'Setoran' => $deposits->with(['resident:id,full_name', 'officer:id,full_name'])->orderByPostedAt('asc')->lazy(200)
                ->map(fn (Transaction $tx): array => [
                    $tx->id, $this->localTime($tx->posted_at), $tx->resident?->full_name,
                    $tx->reversal_of_id ? 'Koreksi Setoran' : 'Setoran', $tx->total_amount,
                    $tx->balance_after, $tx->officer?->full_name, $tx->notes, $tx->reversal_of_id,
                ]),
            'Rincian Setoran' => TransactionItem::forTenant($unit)
                ->whereHas('transaction', fn (Builder $query): Builder => $query->where('type', 'deposit')->posted())
                ->with('category:id,name,unit')->orderBy('created_at')->orderBy('id')->lazy(200)
                ->map(fn (TransactionItem $item): array => [
                    $item->transaction_id, $this->localTime($item->created_at), $item->category?->name,
                    $item->category?->unit, (float) $item->weight, $item->price_per_unit_at_transaction, $item->subtotal,
                ]),
            'Pencairan' => (clone $ledger)->where('type', 'withdrawal')
                ->with(['resident:id,full_name', 'officer:id,full_name', 'resolver:id,full_name'])
                ->orderBy('created_at')->orderBy('id')->lazy(200)
                ->map(fn (Transaction $tx): array => [
                    $tx->id, $this->localTime($tx->created_at), $tx->resident?->full_name, $tx->payoutStatusLabel(),
                    $tx->withdrawalChannelLabel(), $tx->total_amount, $this->localTime($tx->payout_approved_at),
                    $this->localTime($tx->payout_paid_at), $this->localTime($tx->payout_cancelled_at),
                    $tx->resolver?->full_name ?? $tx->officer?->full_name, $tx->reversal_of_id,
                    $tx->payout_cancellation_reason ?? $tx->notes,
                ]),
            'Kas Manual' => CashEntry::forTenant($unit)->with('recorder:id,full_name')
                ->orderBy('entry_date')->orderBy('created_at')->orderBy('id')->lazy(200)
                ->map(fn (CashEntry $entry): array => [
                    $entry->id, $entry->entry_date, $entry->categoryLabel(),
                    $entry->direction === CashEntry::INCOME ? $entry->amount : null,
                    $entry->direction === CashEntry::EXPENSE ? $entry->amount : null,
                    $entry->recorder?->full_name, $entry->notes,
                ]),
            'Penjualan' => $sales->with('officer:id,full_name')->orderBy('sale_date')->orderBy('created_at')->orderBy('id')->lazy(200)
                ->map(fn (OfftakerSale $sale): array => [
                    $sale->id, $sale->sale_date, $sale->buyer_name, $sale->reversal_of_id ? 'Koreksi Penjualan' : 'Penjualan',
                    $sale->total_revenue, $sale->total_cost, $sale->gross_profit, $sale->officer?->full_name,
                    $sale->reversal_of_id, $sale->notes,
                ]),
            'Rincian Penjualan' => OfftakerSaleItem::forTenant($unit)->with(['sale:id,sale_date', 'category:id,name,unit'])
                ->orderBy('created_at')->orderBy('id')->lazy(200)->map(fn (OfftakerSaleItem $item): array => [
                    $item->offtaker_sale_id, $item->sale?->sale_date, $item->category?->name, $item->category?->unit,
                    (float) $item->weight, $item->selling_price_per_unit, $item->subtotal, $item->cost_subtotal, $item->profit_subtotal,
                ]),
            'Stok' => $stock->map(fn (array $item): array => [
                $item['name'], $item['unit'], $item['is_active'] ? 'Aktif' : 'Nonaktif', $item['in_weight'], $item['out_weight'],
                $item['adjustment_weight'], $item['stock_weight'], $item['stock_value'], $item['shrinkage_value'],
            ]),
            'Stok Opname' => StockAdjustment::forTenant($unit)->with(['category:id,name,unit', 'officer:id,full_name'])
                ->orderBy('created_at')->orderBy('id')->lazy(200)->map(fn (StockAdjustment $adjustment): array => [
                    $adjustment->id, $this->localTime($adjustment->created_at), $adjustment->category?->name, $adjustment->category?->unit,
                    (float) $adjustment->system_weight, (float) $adjustment->counted_weight, (float) $adjustment->weight,
                    $adjustment->cost_value, $adjustment->officer?->full_name, $adjustment->reason,
                ]),
            'Saldo Warga' => Profile::forTenant($unit)->where('role', 'resident')
                ->select('id', 'full_name', 'savings_type', 'balance', 'deactivated_at', 'registration_requested_at')
                ->withSum(['transactions as held_balance' => fn (Builder $query): Builder => $query->pendingPayout()], 'total_amount')
                ->orderBy('full_name')->orderBy('id')->lazy(200)->map(fn (Profile $resident): array => [
                    $resident->id, $resident->full_name, $resident->savings_type_label,
                    $resident->isDeactivated() ? 'Nonaktif' : ($resident->isAwaitingApproval() ? 'Menunggu Persetujuan' : 'Aktif'),
                    $resident->balance, (int) $resident->held_balance, $resident->balance + (int) $resident->held_balance,
                ]),
        ]);
    }

    private function localTime(?CarbonInterface $date): ?CarbonInterface
    {
        return $date?->copy()->timezone(config('app.business_timezone'));
    }
}
