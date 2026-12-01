<?php

namespace App\Services;

use App\Enums\PurchaseStatus;
use App\Enums\StockMovementType;
use App\Models\Product;
use App\Models\Purchase;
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
