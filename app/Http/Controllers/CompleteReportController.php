<?php

namespace App\Http\Controllers;

use App\Models\OperatingExpense;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use App\Services\ReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class CompleteReportController extends Controller
{
    public function __invoke(Request $request, ReportService $reports): View
    {
        $data = $request->validate([
            'bulan' => ['nullable', 'date_format:Y-m'],
            'dari' => ['nullable', 'required_with:sampai', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'required_with:dari', 'date_format:Y-m-d', 'after_or_equal:dari'],
            'cetak' => ['nullable', 'in:1'],
        ]);
        $branchId = $request->user()->branch_id;
        abort_unless($branchId, 403);
        if (! empty($data['bulan'])) {
            $month = Carbon::createFromFormat('!Y-m', $data['bulan']);
            $from = $month->copy()->startOfMonth()->toDateString();
            $to = $month->copy()->endOfMonth()->toDateString();
        } else {
            $from = $data['dari'] ?? now()->startOfMonth()->toDateString();
            $to = $data['sampai'] ?? now()->toDateString();
        }
        $print = ($data['cetak'] ?? null) === '1';
        $summary = $reports->summary($branchId, $from, $to);
        $series = $reports->dailySeries($branchId, $from, $to);
        $expenseQuery = OperatingExpense::query()->where('branch_id', $branchId)->whereDate('expense_date', '>=', $from)->whereDate('expense_date', '<=', $to);
        $hasExpenses = (clone $expenseQuery)->exists();
        $expenseTotal = (float) (clone $expenseQuery)->sum('amount');
        $expenseCategories = (clone $expenseQuery)->select('category')->selectRaw('SUM(amount) AS total')
            ->groupBy('category')->orderBy('category')->get();
        $expenseRows = (clone $expenseQuery)->orderByDesc('expense_date')->orderByDesc('id');

        // Pergerakan dan penjualan diagregasi terpisah untuk menghindari penggandaan baris.
        $movements = DB::table('stock_movements')->where('branch_id', $branchId)
            ->whereDate('created_at', '>=', $from)->whereDate('created_at', '<=', $to)
            ->select('product_id')
            ->selectRaw("SUM(CASE WHEN quantity > 0 THEN quantity ELSE 0 END) AS qty_in")
            ->selectRaw("SUM(CASE WHEN quantity < 0 THEN -quantity ELSE 0 END) AS qty_out")
            ->groupBy('product_id');
        $movementRows = DB::table('stock_movements as sm')
            ->join('products as p', 'p.id', '=', 'sm.product_id')
            ->leftJoin('users as u', 'u.id', '=', 'sm.user_id')
            ->where('sm.branch_id', $branchId)
            ->whereDate('sm.created_at', '>=', $from)->whereDate('sm.created_at', '<=', $to)
            ->select('sm.created_at', 'sm.type', 'sm.quantity', 'sm.balance_after', 'sm.cost_total',
                'sm.note', 'p.sku', 'p.name', 'p.unit', 'u.name as user_name')
            ->orderByDesc('sm.created_at')->orderByDesc('sm.id');
        $sold = DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.branch_id', $branchId)->where('sales.status', 'selesai')
            ->whereDate('sales.sold_at', '>=', $from)->whereDate('sales.sold_at', '<=', $to)
            ->select('sale_items.product_id')->selectRaw('SUM(sale_items.subtotal) AS revenue')
            ->selectRaw('SUM(sale_items.cogs_total) AS cogs')->selectRaw('SUM(sale_items.gross_profit) AS gross_profit')
            ->groupBy('sale_items.product_id');
        $adjustments = DB::table('purchase_corrections')->where('branch_id', $branchId)
            ->whereDate('created_at', '>=', $from)->whereDate('created_at', '<=', $to)
            ->select('product_id')->selectRaw('SUM(cogs_adjustment) AS cogs_adjustment')->groupBy('product_id');
        $products = DB::table('products')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->leftJoin('stocks', function ($join) use ($branchId) {
                $join->on('stocks.product_id', '=', 'products.id')->where('stocks.branch_id', '=', $branchId);
            })
            ->leftJoinSub($movements, 'movements', 'movements.product_id', '=', 'products.id')
            ->leftJoinSub($sold, 'sold', 'sold.product_id', '=', 'products.id')
            ->leftJoinSub($adjustments, 'adjustments', 'adjustments.product_id', '=', 'products.id')
            ->select('products.id', 'products.sku', 'products.barcode', 'products.name', 'products.unit',
                'products.sell_price', 'products.is_active', 'products.deleted_at', 'categories.name AS category')
            ->selectRaw('COALESCE(stocks.quantity, 0) AS stock_now, COALESCE(movements.qty_in, 0) AS qty_in, COALESCE(movements.qty_out, 0) AS qty_out')
            ->selectRaw('COALESCE(sold.revenue, 0) AS revenue, COALESCE(sold.cogs, 0) + COALESCE(adjustments.cogs_adjustment, 0) AS cogs, COALESCE(sold.gross_profit, 0) - COALESCE(adjustments.cogs_adjustment, 0) AS gross_profit')
            ->orderBy('products.name')->orderBy('products.id');

        return view('reports.complete', [
            'from' => $from, 'to' => $to, 'month' => $data['bulan'] ?? '', 'print' => $print,
            'summary' => $summary, 'series' => $print ? $series : $this->paginateSeries($series, $request), 'expenseTotal' => $expenseTotal, 'hasExpenses' => $hasExpenses, 'expenseCategories' => $expenseCategories,
            'expenses' => $print ? $expenseRows->get() : $this->paginateQuery($expenseRows, $request, 'expense_page', 'cost-heading'),
            'products' => $print ? $products->get() : $this->paginateQuery($products, $request, 'product_page', 'produk-heading'),
            'movementRows' => $print ? $movementRows->get() : $this->paginateQuery($movementRows, $request, 'movement_page', 'movement-heading'),
            'categories' => OperatingExpense::CATEGORIES,
            'branch' => $request->user()->branch,
        ]);
    }

    /** Clamp stale page links after filters or deletions reduce the result count. */
    private function paginateQuery($query, Request $request, string $pageName, string $anchor): LengthAwarePaginator
    {
        $total = (clone $query)->getCountForPagination();
        $lastPage = max(1, (int) ceil($total / 10));
        $page = min($lastPage, max(1, (int) $request->query($pageName, 1)));
        return $query->paginate(10, ['*'], $pageName, $page, $total)->withQueryString()->fragment($anchor);
    }

    private function paginateSeries(Collection $series, Request $request): LengthAwarePaginator
    {
        $lastPage = max(1, (int) ceil($series->count() / 10));
        $page = min($lastPage, max(1, (int) $request->query('sales_page', 1)));
        return (new LengthAwarePaginator($series->forPage($page, 10)->values(), $series->count(), 10, $page,
            ['path' => $request->url(), 'pageName' => 'sales_page']))->withQueryString()->fragment('sales-heading');
    }
}
