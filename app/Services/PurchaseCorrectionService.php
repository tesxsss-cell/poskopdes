<?php

namespace App\Services;

use App\Enums\PurchaseStatus;
use App\Enums\StockMovementType;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseCorrection;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\SaleItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Koreksi satu baris dengan penyesuaian HPP dicatat pada periode saat koreksi. */
class PurchaseCorrectionService
{
    private function avg(int $balance, float $average, int $quantity, float $cost): float
    {
        if ($quantity === 0) return $average;
        return round($balance <= 0 ? $cost : (($balance * $average + $quantity * $cost) / ($balance + $quantity)), 4, PHP_ROUND_HALF_UP);
    }

    public function plan(Purchase $purchase, int $itemId, int $newQuantity, float $newCost, string $reason, bool $lock = false): array
    {
        $reason = trim($reason);
        $newCost = round($newCost, 2, PHP_ROUND_HALF_UP);
        if ($purchase->status !== PurchaseStatus::Posted || mb_strlen($reason) < 3 || mb_strlen($reason) > 255 || $newQuantity < 0 || $newQuantity > 100000 || $newCost < 0 || $newCost > 999999999) {
            throw new RuntimeException('Status, alasan, jumlah, atau harga koreksi tidak valid.');
        }
        $item = $purchase->items()->whereKey($itemId)->first();
        if (! $item) throw new RuntimeException('Barang tidak ada pada dokumen ini.');
        $query = Product::withTrashed()->whereKey($item->product_id);
        if ($lock) $query->lockForUpdate();
        $product = $query->firstOrFail();
        $query = Stock::where('product_id', $item->product_id)->where('branch_id', $purchase->branch_id);
        if ($lock) $query->lockForUpdate();
        $stock = $query->first();
        $base = StockMovement::where('branch_id', $purchase->branch_id)->where('product_id', $item->product_id);
        $origin = (clone $base)->where('reference_type', $purchase->getMorphClass())->where('reference_id', $purchase->id)
            ->where('type', StockMovementType::PembelianMasuk->value)->latest('id')->first();
        if (! $stock || ! $origin || $origin->unit_cost === null || $origin->quantity !== $item->quantity || round((float) $origin->unit_cost, 2) !== round((float) $item->unit_cost, 2)) {
            throw new RuntimeException('Riwayat penerimaan tidak cocok dengan kartu stok. Koreksi ditahan.');
        }
        if ($newQuantity === $item->quantity && $newCost === round((float) $item->unit_cost, 2)) {
            throw new RuntimeException('Jumlah dan harga tidak berubah.');
        }
        $before = (clone $base)->where('id', '<', $origin->id)->latest('id')->first();
        $initialQty = $origin->balance_after - $origin->quantity;
        if ($initialQty < 0 || (! $before && $initialQty !== 0) || ($before && $before->balance_after !== $initialQty) || ($initialQty > 0 && (! $before || $before->avg_cost_after === null))) {
            throw new RuntimeException('Saldo sebelum penerimaan tidak dapat diverifikasi. Koreksi ditahan.');
        }
        $oldQty = $initialQty; $newQty = $initialQty;
        $oldAvg = $newAvg = $before ? (float) ($before->avg_cost_after ?? 0) : 0.0;
        $oldSales = 0.0; $newSales = 0.0; $salesCount = 0; $trace = [];
        $moves = (clone $base)->where('id', '>=', $origin->id)->orderBy('id')->limit(1001)->get();
        if ($moves->count() > 1000) throw new RuntimeException('Koreksi ditahan: lebih dari 1.000 pergerakan perlu diperiksa secara khusus.');
        $verifiedSales = [];
        foreach ($moves as $move) {
            $type = $move->type;
            if ($type === StockMovementType::PembelianMasuk) {
                if ($move->quantity <= 0) throw new RuntimeException('Kartu stok penerimaan tidak valid.');
                $n = $move->id === $origin->id ? $newQuantity : $move->quantity;
                $cost = $move->id === $origin->id ? $newCost : (float) $move->unit_cost;
                $oldAvg = $this->avg($oldQty, $oldAvg, $move->quantity, (float) $move->unit_cost);
                $newAvg = $this->avg($newQty, $newAvg, $n, $cost);
                $oldQty += $move->quantity; $newQty += $n;
            } elseif ($type === StockMovementType::PenjualanKeluar) {
                $sold = -$move->quantity;
                if ($sold <= 0 || $oldQty < $sold || $newQty < $sold) {
                    throw new RuntimeException('Koreksi ditahan: jumlah baru menyebabkan stok negatif pada riwayat penjualan.');
                }
                $oldLine = round($sold * $oldAvg, 2, PHP_ROUND_HALF_UP);
                if ($move->cost_total === null || round((float) $move->cost_total, 2) !== $oldLine) throw new RuntimeException('HPP penjualan tidak cocok dengan kartu stok. Koreksi ditahan.');
                // Reports use sale_items, so validate both the movement and its immutable source.
                $saleItem = $move->reference_type === (new SaleItem)->getMorphClass() ? SaleItem::with('sale')->find($move->reference_id) : null;
                if (! $saleItem || ! $saleItem->sale || $saleItem->sale->branch_id !== $purchase->branch_id
                    || $saleItem->sale->status->value !== 'selesai' || $saleItem->product_id !== $item->product_id
                    || $saleItem->quantity !== $sold || round((float) $saleItem->unit_cost, 4) !== round($oldAvg, 4)
                    || round((float) $saleItem->cogs_total, 2) !== $oldLine
                    || (clone $base)->where('reference_type', $move->reference_type)->where('reference_id', $move->reference_id)->count() !== 1) {
                    throw new RuntimeException('Baris penjualan tidak cocok dengan kartu stok. Koreksi ditahan.');
                }
                $sale = $saleItem->sale;
                if (! isset($verifiedSales[$sale->id])) {
                    $recordedCogs = (float) $sale->items()->sum('cogs_total');
                    $recordedProfit = (float) $sale->items()->sum('gross_profit');
                    if (round((float) $sale->cogs_total, 2) !== round($recordedCogs, 2)
                        || round((float) $sale->gross_profit, 2) !== round($recordedProfit, 2)
                        || round((float) $sale->gross_profit, 2) !== round((float) $sale->total - (float) $sale->cogs_total, 2)) {
                        throw new RuntimeException('Total HPP atau laba pada penjualan tidak konsisten. Koreksi ditahan.');
                    }
                    $verifiedSales[$sale->id] = true;
                }
                $newLine = round($sold * $newAvg, 2, PHP_ROUND_HALF_UP);
                $oldSales += $oldLine; $newSales += $newLine; $salesCount++;
                $trace[] = ['movement_id' => $move->id, 'old_cogs' => $oldLine, 'new_cogs' => $newLine];
                $oldQty -= $sold; $newQty -= $sold;
            } else {
                throw new RuntimeException('Koreksi ditahan: ada pembatalan atau koreksi stok setelah penerimaan ini. Riwayat memerlukan pemeriksaan lebih lanjut.');
            }
            if ($oldQty !== $move->balance_after || $move->avg_cost_after === null || round($oldAvg, 4) !== round((float) $move->avg_cost_after, 4)) {
                throw new RuntimeException('Kartu stok tidak konsisten. Koreksi ditahan.');
            }
        }
        if ($oldQty !== $stock->quantity || round($oldAvg, 4) !== round((float) $stock->avg_cost, 4)) {
            throw new RuntimeException('Saldo stok saat ini tidak cocok dengan kartu stok. Koreksi ditahan.');
        }
        return [
            'purchase_id' => $purchase->id, 'item_id' => $item->id, 'product_id' => $product->id, 'product_name' => $product->name,
            'branch_id' => $purchase->branch_id, 'old_quantity' => $item->quantity, 'new_quantity' => $newQuantity,
            'old_unit_cost' => round((float) $item->unit_cost, 2), 'new_unit_cost' => $newCost,
            'sell_price' => round((float) $product->sell_price, 2), 'reason' => $reason,
            'old_stock_quantity' => $oldQty, 'new_stock_quantity' => $newQty, 'old_stock_avg' => $oldAvg, 'new_stock_avg' => $newAvg,
            'inventory_delta' => round($newQty * $newAvg - $oldQty * $oldAvg, 2, PHP_ROUND_HALF_UP),
            'cogs_adjustment' => round($newSales - $oldSales, 2, PHP_ROUND_HALF_UP),
            'sales_count' => $salesCount, 'origin_movement_id' => $origin->id,
            'last_movement_id' => $moves->last()->id, 'sales_trace' => $trace,
        ];
    }

    public function signature(array $plan): string
    {
        return hash_hmac('sha256', json_encode($plan, JSON_THROW_ON_ERROR), config('app.key'));
    }

    public function commit(Purchase $purchase, int $itemId, int $newQuantity, float $newCost, string $reason, string $signature, int $userId, bool $confirmHighPrice): PurchaseCorrection
    {
        return DB::transaction(function () use ($purchase, $itemId, $newQuantity, $newCost, $reason, $signature, $userId, $confirmHighPrice) {
            $purchase = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            $plan = $this->plan($purchase, $itemId, $newQuantity, $newCost, $reason, true);
            if (! hash_equals($this->signature($plan), $signature)) throw new RuntimeException('Data stok atau harga berubah sejak pratinjau. Buat pratinjau baru.');
            if ($plan['new_unit_cost'] > $plan['sell_price'] && ! $confirmHighPrice) throw new RuntimeException('Harga beli lebih tinggi dari harga jual. Konfirmasi diperlukan.');
            $correction = PurchaseCorrection::create([
                'code' => 'KR-'.now()->format('ymd').'-'.strtoupper((string) Str::ulid()),
                'purchase_id' => $purchase->id, 'purchase_item_id' => $plan['item_id'], 'product_id' => $plan['product_id'],
                'branch_id' => $purchase->branch_id, 'user_id' => $userId, 'old_quantity' => $plan['old_quantity'],
                'new_quantity' => $plan['new_quantity'], 'old_unit_cost' => $plan['old_unit_cost'], 'new_unit_cost' => $plan['new_unit_cost'],
                'stock_delta' => $plan['new_stock_quantity'] - $plan['old_stock_quantity'], 'old_stock_avg' => $plan['old_stock_avg'],
                'new_stock_avg' => $plan['new_stock_avg'], 'inventory_delta' => $plan['inventory_delta'],
                'cogs_adjustment' => $plan['cogs_adjustment'], 'reason' => $plan['reason'], 'calculation_snapshot' => $plan,
            ]);
            $stock = Stock::where('branch_id', $purchase->branch_id)->where('product_id', $plan['product_id'])->lockForUpdate()->firstOrFail();
            $stock->update(['quantity' => $plan['new_stock_quantity'], 'avg_cost' => $plan['new_stock_avg']]);
            StockMovement::create(['product_id' => $plan['product_id'], 'branch_id' => $purchase->branch_id,
                'type' => StockMovementType::KoreksiPenerimaan, 'quantity' => $plan['new_stock_quantity'] - $plan['old_stock_quantity'],
                'balance_after' => $plan['new_stock_quantity'], 'avg_cost_after' => $plan['new_stock_avg'],
                'unit_cost' => $plan['new_unit_cost'], 'cost_total' => abs($plan['inventory_delta']),
                'reference_type' => $correction->getMorphClass(), 'reference_id' => $correction->id,
                'user_id' => $userId, 'note' => 'Koreksi '.$correction->code.' / '.$purchase->code]);
            return $correction;
        }, 3);
    }
}
