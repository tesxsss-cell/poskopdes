@extends('layouts.app')
@section('title', 'Koreksi '.$purchase->code)
@section('content')
    <div class="rounded-xl bg-white p-6 shadow">
        <h1 class="text-lg font-semibold">Koreksi penerimaan {{ $purchase->code }}</h1>
        <p class="mt-2 text-sm text-slate-600">Koreksi satu barang per dokumen. Dokumen asli dan laporan penjualan lama tetap; dampak HPP penjualan dicatat pada periode koreksi. Koreksi ulang barang yang telah dikoreksi atau riwayat yang tidak lengkap ditahan.</p>
        @if (!$plan)
            <form method="POST" action="{{ route('purchases.correction.preview', $purchase) }}" class="mt-4 space-y-3">
                @csrf
                <label class="block">Barang asli
                    <select name="item_id" required class="mt-1 w-full rounded border px-3 py-2">
                        @foreach ($purchase->items as $item)
                            <option value="{{ $item->id }}" @selected(old('item_id') == $item->id)>{{ $item->product->name ?? ('ID '.$item->product_id) }} — {{ $item->quantity }} × Rp {{ number_format((float)$item->unit_cost, 2, ',', '.') }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block">Jumlah yang benar <input type="number" name="new_quantity" min="0" max="100000" value="{{ old('new_quantity') }}" required class="mt-1 w-full rounded border px-3 py-2"></label>
                <label class="block">Harga beli per unit yang benar <input type="number" name="new_unit_cost" min="0" max="999999999" step="0.01" value="{{ old('new_unit_cost') }}" required class="mt-1 w-full rounded border px-3 py-2"></label>
                <label class="block">Alasan koreksi <input name="reason" required minlength="3" maxlength="255" value="{{ old('reason') }}" class="mt-1 w-full rounded border px-3 py-2" placeholder="Contoh: salah input harga satuan"></label>
                <button class="rounded-md bg-brand-700 px-4 py-2 text-white">Pratinjau dampak</button>
                <a class="ml-2 underline" href="{{ route('purchases.show', $purchase) }}">Kembali</a>
            </form>
        @else
            <div class="mt-4 space-y-2 text-sm">
                <p><strong>{{ $plan['product_name'] }}</strong></p>
                <p>Jumlah penerimaan: {{ $plan['old_quantity'] }} → {{ $plan['new_quantity'] }}</p>
                <p>Harga beli: Rp {{ number_format($plan['old_unit_cost'], 2, ',', '.') }} → Rp {{ number_format($plan['new_unit_cost'], 2, ',', '.') }}</p>
                <p>Stok saat ini: {{ $plan['old_stock_quantity'] }} → {{ $plan['new_stock_quantity'] }}</p>
                <p>HPP rata-rata stok: Rp {{ number_format($plan['old_stock_avg'], 4, ',', '.') }} → Rp {{ number_format($plan['new_stock_avg'], 4, ',', '.') }}</p>
                <p>Perubahan nilai stok: Rp {{ number_format($plan['inventory_delta'], 2, ',', '.') }}</p>
                <p>Penyesuaian HPP periode sekarang: Rp {{ number_format($plan['cogs_adjustment'], 2, ',', '.') }} ({{ $plan['sales_count'] }} baris penjualan terdampak)</p>
                <p>Alasan: {{ $plan['reason'] }}</p>
            </div>
            <form method="POST" action="{{ route('purchases.correction.commit', $purchase) }}" class="mt-4 space-y-3" data-admin-confirm data-title="Simpan koreksi?" data-message="Stok dan HPP sekarang akan berubah. Penyesuaian HPP dicatat pada periode koreksi; penjualan lama tidak diubah." data-item="{{ $purchase->code }}" data-confirm-label="Ya, simpan koreksi">
                @csrf
                @foreach (['item_id','new_quantity','new_unit_cost','reason'] as $field)
                    <input type="hidden" name="{{ $field }}" value="{{ $plan[$field] }}">
                @endforeach
                <input type="hidden" name="signature" value="{{ $signature }}">
                @if ($plan['new_unit_cost'] > $plan['sell_price'])
                    <p role="alert" class="text-red-700">Harga beli lebih tinggi dari harga jual Rp {{ number_format($plan['sell_price'], 2, ',', '.') }}.</p>
                    <label class="block text-red-700"><input type="checkbox" name="confirm_high_price" value="1" required> Saya menyetujui harga tersebut</label>
                @endif
                <label class="block"><input type="checkbox" name="confirm_apply" value="1" required> Saya telah memeriksa dampak koreksi</label>
                <button type="button" data-admin-confirm-trigger class="rounded-md bg-red-700 px-4 py-2 text-white">Simpan koreksi</button>
                <a class="ml-2 underline" href="{{ route('purchases.correction.form', $purchase) }}">Ubah data</a>
            </form>
        @endif
    </div>
@endsection
