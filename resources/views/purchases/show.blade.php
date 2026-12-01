@extends('layouts.app')

@section('title', 'Penerimaan '.$purchase->code)

@section('content')
    <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="text-lg font-semibold text-slate-900">Penerimaan {{ $purchase->code }}</h1>
            <p class="text-xs text-slate-500">Dibuat oleh {{ $purchase->user->name ?? '-' }} &middot; {{ $purchase->created_at?->format('d M Y H:i') }}</p>
        </div>
        <div class="flex items-center gap-2">
            @if ($purchase->isDraft())
                <a href="{{ route('purchases.edit', $purchase) }}" class="rounded-md bg-slate-200 px-4 py-2 text-sm">Edit draft</a>
                <form method="POST" action="{{ route('purchases.post', $purchase) }}"
                      data-admin-confirm data-title="Posting penerimaan?" data-message="Stok akan bertambah dan HPP rata-rata diperbarui setelah dokumen diposting." data-item="{{ $purchase->code }}" data-confirm-label="Ya, posting" data-tone="primary">
                    @csrf
                    @if (count($priceWarnings))
                        <input type="hidden" name="price_warning_hash" value="{{ $priceWarningHash }}">
                        <label class="mr-2 text-sm text-red-700"><input type="checkbox" name="confirm_price" value="1" required> Saya menyetujui harga beli yang melebihi harga jual di bawah</label>
                    @endif
                    <button type="button" data-admin-confirm-trigger class="rounded-md bg-brand-700 px-4 py-2 text-sm font-medium text-white hover:bg-brand-800">Posting ke stok</button>
                </form>
            @endif
            <a href="{{ route('purchases.index') }}" class="text-sm text-slate-600 hover:underline">Kembali</a>
        </div>
    </div>

    @if ($purchase->isDraft() && count($priceWarnings))
        <div role="alert" class="mb-4 rounded-lg bg-red-50 p-4 text-sm text-red-800">
            <strong>Harga beli melebihi harga jual:</strong>
            <ul class="list-disc pl-5">
                @foreach ($priceWarnings as $warning)
                    <li>{{ $warning['name'] }}: beli Rp {{ number_format((float) $warning['unit_cost'], 2, ',', '.') }}, jual Rp {{ number_format((float) $warning['sell_price'], 2, ',', '.') }}</li>
                @endforeach
            </ul>
            Periksa angka atau konfirmasi sebelum posting.
        </div>
    @endif

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="rounded-xl bg-white p-4 shadow">
            <dl class="space-y-2 text-sm">
                <div class="flex justify-between"><dt class="text-slate-500">Status</dt><dd class="font-medium">{{ $purchase->status->label() }}</dd></div>
                <div class="flex justify-between"><dt class="text-slate-500">Pemasok</dt><dd>{{ $purchase->supplier->name ?? '-' }}</dd></div>
                <div class="flex justify-between"><dt class="text-slate-500">Masuk ke</dt><dd>{{ $purchase->branch->name ?? '-' }}</dd></div>
                <div class="flex justify-between"><dt class="text-slate-500">Tanggal</dt><dd>{{ $purchase->purchase_date?->format('d M Y') }}</dd></div>
                <div class="flex justify-between"><dt class="text-slate-500">Diposting</dt><dd>{{ $purchase->posted_at?->format('d M Y H:i') ?? 'belum' }}</dd></div>
                <div class="flex justify-between border-t border-slate-200 pt-2"><dt class="text-slate-500">Total nilai</dt><dd class="font-semibold">Rp {{ number_format((float) $purchase->total_cost, 0, ',', '.') }}</dd></div>
            </dl>
            @if ($purchase->note)
                <p class="mt-3 rounded-md bg-slate-50 px-3 py-2 text-xs text-slate-600">{{ $purchase->note }}</p>
            @endif
        </div>

        <div class="lg:col-span-2 overflow-x-auto rounded-xl bg-white shadow">
            <table class="w-full text-sm">
                <thead class="bg-slate-50 text-left text-xs uppercase text-slate-500">
                    <tr>
                        <th class="px-4 py-3">Barang</th>
                        <th class="px-4 py-3 text-right">Jumlah</th>
                        <th class="px-4 py-3 text-right">Harga beli</th>
                        <th class="px-4 py-3 text-right">Subtotal</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($purchase->items as $item)
                        <tr>
                            <td class="px-4 py-3">
                                <div class="font-medium">{{ $item->product->name ?? '-' }}</div>
                                <div class="text-xs text-slate-400">{{ $item->product->sku ?? '' }}</div>
                            </td>
                            <td class="px-4 py-3 text-right">{{ $item->quantity }} {{ $item->product->unit ?? '' }}</td>
                            <td class="px-4 py-3 text-right">Rp {{ number_format((float) $item->unit_cost, 0, ',', '.') }}</td>
                            <td class="px-4 py-3 text-right">Rp {{ number_format((float) $item->subtotal, 0, ',', '.') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endsection
