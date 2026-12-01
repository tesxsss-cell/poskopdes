<?php

namespace App\Services;

use App\Enums\PurchaseStatus;
use App\Enums\StockMovementType;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Services\Concerns\GeneratesDocumentCode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * HF-03 Penerimaan barang dari pemasok.
 * Penerimaan yang diposting memperbarui HPP rata-rata di lokasi penerimaan.
 */
class PurchaseService
{
    use GeneratesDocumentCode;

    public function __construct(private readonly InventoryService $inventory) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array{product_id: int, quantity: int, unit_cost: float}>  $items
     */
    public function create(array $data, array $items, int $userId): Purchase
    {
        return DB::transaction(function () use ($data, $items, $userId) {
            $purchase = Purchase::create([
                'code' => $this->nextDocumentCode('PB', 'purchases'),
                'supplier_id' => $data['supplier_id'],
                'branch_id' => $data['branch_id'],
                'user_id' => $userId,
                'purchase_date' => $data['purchase_date'] ?? now()->toDateString(),
                'status' => PurchaseStatus::Draft,
                'note' => $data['note'] ?? null,
            ]);

            $total = 0.0;

            foreach ($items as $item) {
                $subtotal = round($item['quantity'] * $item['unit_cost'], 2);
                $total += $subtotal;

                $purchase->items()->create([
                    'product_id' => $item['product_id'],
                    'quantity' => $item['quantity'],
                    'unit_cost' => $item['unit_cost'],
                    'subtotal' => $subtotal,
                ]);
            }

            $purchase->update(['total_cost' => round($total, 2)]);

            return $purchase->load('items');
        });
    }

    /** Draft saja yang boleh diubah; penguncian mencegah balapan dengan posting. */
    public function updateDraft(Purchase $purchase, array $data, array $items): Purchase
    {
        return DB::transaction(function () use ($purchase, $data, $items) {
            $purchase = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            if (! $purchase->isDraft()) {
                throw new RuntimeException('Hanya draft yang dapat diedit.');
            }
            $purchase->update(['supplier_id' => $data['supplier_id'], 'purchase_date' => $data['purchase_date'], 'note' => $data['note'] ?? null]);
            $purchase->items()->delete();
            $total = 0;
            foreach ($items as $item) {
                $subtotal = round($item['quantity'] * $item['unit_cost'], 2);
                $purchase->items()->create([...$item, 'subtotal' => $subtotal]);
                $total += $subtotal;
            }
            $purchase->update(['total_cost' => round($total, 2)]);
            return $purchase->fresh('items');
        }, 3);
    }

    /** Peringatan berdasarkan harga jual terkini, bukan harga dari browser. */
    public function priceWarnings(Purchase $purchase, bool $lock = false): array
    {
        $items = $purchase->items()->orderBy('product_id')->get();
        $query = Product::withTrashed()->whereIn('id', $items->pluck('product_id'))->orderBy('id');
        if ($lock) { $query->lockForUpdate(); }
        $products = $query->get()->keyBy('id');
        $warnings = [];
        foreach ($items as $item) {
            $product = $products->get($item->product_id);
            if (! $product) { throw new RuntimeException('Barang pada dokumen tidak ditemukan.'); }
            if ((float) $item->unit_cost > (float) $product->sell_price) {
                $warnings[] = ['product_id' => $product->id, 'name' => $product->name,
                    'unit_cost' => (string) $item->unit_cost, 'sell_price' => (string) $product->sell_price];
            }
        }
        return $warnings;
    }

    public function priceWarningHash(Purchase $purchase, bool $lock = false): string
    {
        return hash('sha256', json_encode($this->priceWarnings($purchase, $lock), JSON_THROW_ON_ERROR));
    }

    /**
     * Batalkan posting hanya jika penerimaan ini merupakan pergerakan terakhir
     * untuk semua barang. Dengan demikian HPP penjualan historis tidak ditulis ulang.
     */
    public function unpost(Purchase $purchase, int $userId, string $reason): Purchase
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 255) {
            throw new RuntimeException('Alasan wajib diisi, antara 3 dan 255 karakter.');
        }
        return DB::transaction(function () use ($purchase, $userId, $reason) {
            $purchase = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            if ($purchase->status !== PurchaseStatus::Posted) {
                throw new RuntimeException('Hanya dokumen yang sudah diposting dapat dibatalkan postingnya.');
            }
            $items = $purchase->items()->orderBy('product_id')->get();
            if ($items->isEmpty() || $items->pluck('product_id')->unique()->count() !== $items->count()) {
                throw new RuntimeException('Rincian penerimaan tidak valid. Pembatalan dihentikan.');
            }
            $locked = [];
            foreach ($items as $item) {
                $stock = Stock::where('branch_id', $purchase->branch_id)->where('product_id', $item->product_id)->lockForUpdate()->first();
                $base = StockMovement::where('branch_id', $purchase->branch_id)->where('product_id', $item->product_id);
                $movement = (clone $base)->where('reference_type', $purchase->getMorphClass())
                    ->where('reference_id', $purchase->id)->where('type', StockMovementType::PembelianMasuk->value)->latest('id')->first();
                if (! $stock || ! $movement || (clone $base)->where('id', '>', $movement->id)->exists()) {
                    throw new RuntimeException('Pembatalan ditolak: ada pergerakan stok setelah penerimaan atau riwayat stok tidak lengkap. HPP penjualan lama harus ditangani melalui koreksi terpisah.');
                }
                if ($movement->quantity !== $item->quantity || $stock->quantity !== $movement->balance_after
                    || round((float) $movement->unit_cost, 2) !== round((float) $item->unit_cost, 2)
                    || round((float) $stock->avg_cost, 4) !== round((float) $movement->avg_cost_after, 4)) {
                    throw new RuntimeException('Pembatalan ditolak karena data penerimaan dan kartu stok tidak konsisten.');
                }
                $beforeQty = $movement->balance_after - $movement->quantity;
                $previous = (clone $base)->where('id', '<', $movement->id)->latest('id')->first();
                if ($beforeQty < 0 || ($previous && $previous->balance_after !== $beforeQty)
                    || (! $previous && $beforeQty !== 0) || ($beforeQty > 0 && (! $previous || $previous->avg_cost_after === null))) {
                    throw new RuntimeException('Pembatalan ditolak karena saldo stok sebelumnya tidak dapat dibuktikan dari kartu stok.');
                }
                $locked[] = [$stock, $item, $beforeQty, $previous ? (float) $previous->avg_cost_after : 0.0];
            }
            $snapshot = [
                'code' => $purchase->code, 'supplier_id' => $purchase->supplier_id,
                'purchase_date' => $purchase->purchase_date->format('Y-m-d'),
                'posted_at' => $purchase->posted_at?->toDateTimeString(),
                'total_cost' => (string) $purchase->total_cost, 'note' => $purchase->note,
                'items' => $items->map(fn ($item) => ['product_id' => $item->product_id,
                    'product_name' => Product::withTrashed()->find($item->product_id)?->name,
                    'quantity' => $item->quantity, 'unit_cost' => (string) $item->unit_cost,
                    'subtotal' => (string) $item->subtotal])->all(),
            ];
            DB::table('purchase_posting_cancellations')->insert([
                'purchase_id' => $purchase->id, 'user_id' => $userId, 'reason' => $reason,
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
            foreach ($locked as [$stock, $item, $beforeQty, $beforeCost]) {
                $stock->update(['quantity' => $beforeQty, 'avg_cost' => $beforeCost]);
                StockMovement::create([
                    'product_id' => $item->product_id, 'branch_id' => $purchase->branch_id,
                    'type' => StockMovementType::BatalPosting, 'quantity' => -$item->quantity,
                    'balance_after' => $beforeQty, 'avg_cost_after' => $beforeCost,
                    'unit_cost' => $item->unit_cost, 'cost_total' => $item->subtotal,
                    'reference_type' => $purchase->getMorphClass(), 'reference_id' => $purchase->id,
                    'user_id' => $userId, 'note' => 'Batal posting '.$purchase->code,
                ]);
            }
            $purchase->update(['status' => PurchaseStatus::Draft, 'posted_at' => null]);
            return $purchase->fresh('items');
        }, 3);
    }

    /** Memposting dokumen: stok bertambah dan biaya rata-rata bergerak terbentuk. */
    public function post(Purchase $purchase, int $userId, ?string $confirmationHash = null): Purchase
    {
        if (! $purchase->isDraft()) {
            throw new RuntimeException('Dokumen penerimaan barang ini sudah diposting atau dibatalkan.');
        }

        return DB::transaction(function () use ($purchase, $userId, $confirmationHash) {
            $purchase = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            if (! $purchase->isDraft()) {
                throw new RuntimeException('Dokumen telah diposting.');
            }
            $warnings = $this->priceWarnings($purchase, true);
            $expectedHash = hash('sha256', json_encode($warnings, JSON_THROW_ON_ERROR));
            if ($warnings !== [] && (! is_string($confirmationHash) || ! hash_equals($expectedHash, $confirmationHash))) {
                throw new RuntimeException('Harga beli melebihi harga jual. Periksa kembali rincian dan konfirmasi sebelum posting.');
            }
            $receivedAt = Carbon::parse($purchase->purchase_date)->setTimeFrom(now());

            foreach ($purchase->items as $item) {
                $this->inventory->receive(
                    productId: $item->product_id,
                    branchId: $purchase->branch_id,
                    quantity: $item->quantity,
                    unitCost: (float) $item->unit_cost,
                    reference: $purchase,
                    type: StockMovementType::PembelianMasuk,
                    receivedAt: $receivedAt,
                    userId: $userId,
                    note: 'Penerimaan barang '.$purchase->code,
                );
            }

            $purchase->update([
                'status' => PurchaseStatus::Posted,
                'posted_at' => now(),
            ]);

            return $purchase->fresh('items');
        });
    }

}
