<?php

namespace App\Services;

use App\Enums\SaleStatus;
use App\Models\CashierShift;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Stock;
use App\Models\StockMovement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * HF-06 Dasbor & Pelaporan.
 * Laporan dibatasi berdasarkan rentang tanggal dan satu gerai
 * (controller selalu membatasi data ke satu toko pengguna).
 */
class ReportService
{
    /**
     * Ringkasan penjualan, HPP, dan laba kotor.
     *
     * @return array{transactions: int, items_sold: int, revenue: float, cogs: float, gross_profit: float, average_transaction: float}
     */
    public function summary(?int $branchId, string $from, string $to): array
    {
        $sales = Sale::query()
            ->completed()
            ->forBranch($branchId)
            ->between($from, $to)
            ->selectRaw('COUNT(*) as transactions')
            ->selectRaw('COALESCE(SUM(total), 0) as revenue')
            ->selectRaw('COALESCE(SUM(cogs_total), 0) as cogs')
            ->selectRaw('COALESCE(SUM(gross_profit), 0) as gross_profit')
            ->first();

        $itemsSold = (int) SaleItem::query()
            ->whereHas('sale', fn ($q) => $q->completed()->forBranch($branchId)->between($from, $to))
            ->sum('quantity');

        $adjustment = (float) DB::table('purchase_corrections')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->whereDate('created_at', '>=', $from)->whereDate('created_at', '<=', $to)->sum('cogs_adjustment');
        $transactions = (int) ($sales->transactions ?? 0);
        $revenue = (float) ($sales->revenue ?? 0);

        return [
            'transactions' => $transactions,
            'items_sold' => $itemsSold,
            'revenue' => $revenue,
            'sales_cogs' => (float) ($sales->cogs ?? 0),
            'cogs_adjustment' => $adjustment,
            'cogs' => round((float) ($sales->cogs ?? 0) + $adjustment, 2),
            'gross_profit' => round((float) ($sales->gross_profit ?? 0) - $adjustment, 2),
            'average_transaction' => $transactions > 0 ? round($revenue / $transactions, 2) : 0.0,
        ];
    }

    /** Deret harian untuk grafik laba/rugi. */
    public function dailySeries(?int $branchId, string $from, string $to): Collection
    {
        $sales = Sale::query()->completed()->forBranch($branchId)->between($from, $to)
            ->selectRaw('date(sold_at) as tanggal')->selectRaw('COUNT(*) as transaksi')
            ->selectRaw('COALESCE(SUM(total), 0) as penjualan')
            ->selectRaw('COALESCE(SUM(cogs_total), 0) as hpp')
            ->selectRaw('COALESCE(SUM(gross_profit), 0) as laba_kotor')
            ->groupBy('tanggal')->get();
        $rows = collect($sales->all())->keyBy('tanggal');
        $corrections = DB::table('purchase_corrections')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->whereDate('created_at', '>=', $from)->whereDate('created_at', '<=', $to)
            ->selectRaw('date(created_at) as tanggal')->selectRaw('SUM(cogs_adjustment) as adjustment')
            ->groupBy('tanggal')->get();
        foreach ($corrections as $correction) {
            $row = $rows->get($correction->tanggal) ?? (object) ['tanggal' => $correction->tanggal, 'transaksi' => 0, 'penjualan' => 0, 'hpp' => 0, 'laba_kotor' => 0];
            $row->hpp = round((float) $row->hpp + (float) $correction->adjustment, 2);
            $row->laba_kotor = round((float) $row->laba_kotor - (float) $correction->adjustment, 2);
            $rows->put($correction->tanggal, $row);
        }
        return $rows->sortKeys()->values();
    }

    /** Rekap per bulan dalam satu tahun (dikelompokkan di PHP agar aman untuk MySQL & SQLite). */
    public function monthlySeries(?int $branchId, int $year): Collection
    {
        $from = Carbon::create($year, 1, 1)->toDateString();
        $to = Carbon::create($year, 12, 31)->toDateString();

        return $this->dailySeries($branchId, $from, $to)
            ->groupBy(fn ($row) => Carbon::parse($row->tanggal)->format('Y-m'))
            ->map(fn (Collection $rows, string $month) => [
                'bulan' => $month,
                'nama_bulan' => Carbon::parse($month.'-01')->translatedFormat('F Y'),
                'transaksi' => (int) $rows->sum('transaksi'),
                'penjualan' => (float) $rows->sum('penjualan'),
                'hpp' => (float) $rows->sum('hpp'),
                'laba_kotor' => (float) $rows->sum('laba_kotor'),
            ])
            ->values();
    }

    /** Grafik produk terlaris. */
    public function topProducts(?int $branchId, string $from, string $to, int $limit = 10): Collection
    {
        return SaleItem::query()
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->join('products', 'products.id', '=', 'sale_items.product_id')
            ->where('sales.status', SaleStatus::Selesai->value)
            ->when($branchId, fn ($q) => $q->where('sales.branch_id', $branchId))
            ->whereDate('sales.sold_at', '>=', $from)
            ->whereDate('sales.sold_at', '<=', $to)
            ->selectRaw('products.id, products.name, products.sku')
            ->selectRaw('SUM(sale_items.quantity) as qty_terjual')
            ->selectRaw('SUM(sale_items.subtotal) as nilai_penjualan')
            ->selectRaw('SUM(sale_items.gross_profit) as laba_kotor')
            ->groupBy('products.id', 'products.name', 'products.sku')
            ->orderByDesc('qty_terjual')
            ->limit($limit)
            ->get();
    }

    /** HF-06 Peringatan stok: barang yang menyentuh batas minimum. */
    public function lowStocks(?int $branchId): Collection
    {
        return Stock::query()
            ->with(['product:id,name,sku,unit,min_stock', 'branch:id,name,code'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->whereHas('product', fn ($q) => $q->active())->lowStock()
            ->orderBy('quantity')
            ->get();
    }

    /** Rekap shift kasir: uang tunai di laci vs catatan sistem. */
    public function shiftRecap(?int $branchId, string $from, string $to): Collection
    {
        return CashierShift::query()
            ->with(['user:id,name', 'branch:id,name'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->whereDate('opened_at', '>=', $from)
            ->whereDate('opened_at', '<=', $to)
            ->orderByDesc('opened_at')
            ->get();
    }

    /** Kartu stok satu barang pada satu lokasi. */
    public function stockCard(int $productId, int $branchId, string $from, string $to): Collection
    {
        return StockMovement::query()
            ->with('user:id,name')
            ->where('product_id', $productId)
            ->where('branch_id', $branchId)
            ->whereDate('created_at', '>=', $from)
            ->whereDate('created_at', '<=', $to)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }
}
