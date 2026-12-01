@extends('layouts.app')
@section('title', 'Rekap Laporan Usaha Toko')
@section('content')
@php($rupiah = static fn ($value) => 'Rp ' . preg_replace('/,00$/', '', number_format((float) $value, 2, ',', '.')))
<div class="complete-report" @if($print) data-report-print-ready @endif>
    <header class="report-header">
        <div class="report-header-copy">
            <p class="report-kicker">RINGKASAN USAHA TOKO</p>
            <h1>Rekap laporan</h1>
            <p class="report-period">{{ $branch?->name ?? 'Toko' }} <span aria-hidden="true">·</span> {{ \Illuminate\Support\Carbon::parse($from)->format('d/m/Y') }}–{{ \Illuminate\Support\Carbon::parse($to)->format('d/m/Y') }}</p>
        </div>
        <div class="report-actions no-print">
            <a href="{{ route('reports.expenses.create') }}" class="btn-secondary">+ Catat biaya</a>
            @if ($print)
                <button type="button" class="btn-primary" onclick="window.print()">Cetak / Simpan PDF</button>
            @else
                <button type="button" class="btn-primary" data-report-print-url="{{ route('reports.complete', ['dari' => $from, 'sampai' => $to, 'cetak' => 1]) }}">Cetak / Simpan PDF</button>
            @endif
        </div>
    </header>

    @if ($print)<p class="report-print-help no-print">Pilih “Simpan sebagai PDF” pada dialog cetak. Semua baris ditampilkan.</p>@endif
    @if (!$hasExpenses)
        <div class="report-warning" role="note">
            <strong>Belum ada biaya pada periode ini.</strong> Hasil setelah biaya hanya mengurangi biaya yang tercatat. Periksa biaya lain, pendapatan lain, pajak dan penyesuaian sebelum menggunakan laporan secara resmi.
        </div>
    @endif

    <div class="report-filters no-print" aria-label="Filter periode laporan">
        <form method="GET" action="{{ route('reports.complete') }}" class="report-filter-form">
            <div class="report-filter-heading"><strong>Rentang tanggal</strong><span>Pilih periode yang ingin ditinjau</span></div>
            <label>Dari<input class="field" type="date" name="dari" value="{{ $from }}" required></label>
            <label>Sampai<input class="field" type="date" name="sampai" value="{{ $to }}" required></label>
            <button class="btn-secondary" type="submit">Tampilkan</button>
        </form>
        <form method="GET" action="{{ route('reports.complete') }}" class="report-filter-form report-filter-month">
            <div class="report-filter-heading"><strong>Atau pilih bulan</strong><span>Lihat satu bulan penuh</span></div>
            <label>Bulan<input class="field" type="month" name="bulan" value="{{ $month ?: substr($from, 0, 7) }}" required></label>
            <button class="btn-secondary" type="submit">Tampilkan bulan</button>
        </form>
    </div>

    <nav class="report-jump no-print" aria-label="Lompat ke bagian rekap">
        <span>Langsung ke</span>
        <a href="#ringkasan-heading">Ringkasan</a><a href="#produk-heading">Barang</a><a href="#movement-heading">Pergerakan</a><a href="#sales-heading">Penjualan</a><a href="#cost-heading">Biaya</a>
    </nav>

    <section aria-labelledby="ringkasan-heading" class="report-section report-section-summary">
        <div class="report-section-heading">
            <div><p class="report-section-kicker">01 / RINGKASAN</p><h2 id="ringkasan-heading">Ringkasan periode</h2><p>Gambaran usaha berdasarkan tanggal yang dipilih.</p></div>
            <span class="report-count">{{ number_format($summary['transactions'], 0, ',', '.') }} transaksi</span>
        </div>
        <div class="report-metrics">
            @foreach ([['Penjualan', $summary['revenue']], ['HPP termasuk penyesuaian', $summary['cogs']], ['Laba kotor', $summary['gross_profit']], ['Biaya tercatat', $expenseTotal], ['Hasil setelah biaya tercatat', $summary['gross_profit'] - $expenseTotal]] as [$label, $amount])
                <div class="report-metric"><span>{{ $label }}</span><strong>{{ $rupiah($amount) }}</strong></div>
            @endforeach
        </div>
        <div class="report-explanation" role="note">
            <p>Penyesuaian HPP periode ini: <strong>{{ $rupiah($summary['cogs_adjustment']) }}</strong>. Laba kotor = penjualan − HPP; hasil setelah biaya = laba kotor − biaya tercatat.</p>
            <p>Hasil hanya mencakup biaya yang dimasukkan dan belum tentu laba bersih atau SHU.</p>
        </div>
    </section>

    <section class="report-section" aria-labelledby="produk-heading">
        <div class="report-section-heading"><div><p class="report-section-kicker">02 / PERSEDIAAN</p><h2 id="produk-heading">Barang dan pergerakan</h2><p>Masuk dan keluar sesuai periode. Stok dan harga jual menunjukkan kondisi saat ini, bukan saldo historis.</p></div></div>
        <div class="report-table-wrap table-container" tabindex="0" role="region" aria-label="Tabel barang dan pergerakan, dapat digeser ke samping">
            <table data-server-table class="report-table"><thead><tr><th scope="col">SKU / Barcode</th><th scope="col">Barang / Kategori</th><th scope="col">Satuan</th><th scope="col" class="report-number">Harga jual saat ini</th><th scope="col" class="report-number">Masuk</th><th scope="col" class="report-number">Keluar</th><th scope="col" class="report-number">Stok saat ini</th><th scope="col" class="report-number">Penjualan</th><th scope="col" class="report-number">HPP</th><th scope="col" class="report-number">Laba kotor</th></tr></thead><tbody>
                @forelse ($products as $product)
                    <tr><td class="report-code">{{ $product->sku }}<br><span>{{ $product->barcode ?: '—' }}</span></td><td><strong>{{ $product->name }}</strong><br><span>{{ $product->category ?? 'Tanpa kategori' }}{{ $product->deleted_at ? ' · Diarsipkan' : ($product->is_active ? '' : ' · Nonaktif') }}</span></td><td>{{ $product->unit }}</td><td class="report-number">{{ $rupiah($product->sell_price) }}</td><td class="report-number">{{ number_format((int) $product->qty_in, 0, ',', '.') }}</td><td class="report-number">{{ number_format((int) $product->qty_out, 0, ',', '.') }}</td><td class="report-number">{{ number_format((int) $product->stock_now, 0, ',', '.') }}</td><td class="report-number">{{ $rupiah($product->revenue) }}</td><td class="report-number">{{ $rupiah($product->cogs) }}</td><td class="report-number">{{ $rupiah($product->gross_profit) }}</td></tr>
                @empty <tr><td colspan="10" class="report-empty">Belum ada data barang.</td></tr> @endforelse
            </tbody></table>
        </div>
        @if (!$print && $products->hasPages())<div class="report-pagination no-print">@include('components.pagination', ['paginator' => $products])</div>@endif
    </section>

    <section class="report-section" aria-labelledby="movement-heading">
        <div class="report-section-heading"><div><p class="report-section-kicker">03 / RIWAYAT STOK</p><h2 id="movement-heading">Rincian barang masuk dan keluar</h2><p>Nilai merupakan biaya pergerakan; saldo adalah stok setelah pergerakan tersebut.</p></div></div>
        <div class="report-table-wrap table-container" tabindex="0" role="region" aria-label="Tabel riwayat stok, dapat digeser ke samping">
            <table data-server-table class="report-table"><thead><tr><th scope="col">Waktu</th><th scope="col">Barang</th><th scope="col">Jenis</th><th scope="col" class="report-number">Jumlah</th><th scope="col" class="report-number">Saldo setelah</th><th scope="col" class="report-number">Nilai biaya</th><th scope="col">Petugas / Catatan</th></tr></thead><tbody>
                @forelse ($movementRows as $movement)
                    <tr><td>{{ \Illuminate\Support\Carbon::parse($movement->created_at)->format('d/m/Y H:i') }}</td><td><strong>{{ $movement->name }}</strong><br><span>{{ $movement->sku }}</span></td><td>{{ $movement->type === 'koreksi_penerimaan' ? 'Koreksi penerimaan' : ($movement->quantity > 0 ? 'Masuk' : 'Keluar') }}</td><td class="report-number">{{ number_format(abs((int) $movement->quantity), 0, ',', '.') }} {{ $movement->unit }}</td><td class="report-number">{{ number_format((int) $movement->balance_after, 0, ',', '.') }} {{ $movement->unit }}</td><td class="report-number">{{ $movement->cost_total === null ? 'Belum tercatat' : $rupiah($movement->cost_total) }}</td><td>{{ $movement->user_name ?? 'Sistem' }}<br><span>{{ $movement->note ?? '—' }}</span></td></tr>
                @empty<tr><td colspan="7" class="report-empty">Belum ada pergerakan pada periode ini.</td></tr>@endforelse
            </tbody></table>
        </div>
        @if (!$print && $movementRows->hasPages())<div class="report-pagination no-print">@include('components.pagination', ['paginator' => $movementRows])</div>@endif
    </section>

    <section class="report-section" aria-labelledby="sales-heading">
        <div class="report-section-heading"><div><p class="report-section-kicker">04 / TRANSAKSI</p><h2 id="sales-heading">Penjualan per hari</h2><p>Penjualan selesai dan penyesuaian HPP yang dicatat pada periode pilihan.</p></div></div>
        <div class="report-table-wrap table-container" tabindex="0" role="region" aria-label="Tabel penjualan per hari, dapat digeser ke samping">
            <table data-server-table class="report-table report-table-sales"><thead><tr><th scope="col">Tanggal</th><th scope="col" class="report-number">Transaksi</th><th scope="col" class="report-number">Penjualan</th><th scope="col" class="report-number">HPP</th><th scope="col" class="report-number">Laba kotor</th></tr></thead><tbody>
                @forelse ($series as $row)<tr><td>{{ \Illuminate\Support\Carbon::parse($row->tanggal)->format('d/m/Y') }}</td><td class="report-number">{{ $row->transaksi }}</td><td class="report-number">{{ $rupiah($row->penjualan) }}</td><td class="report-number">{{ $rupiah($row->hpp) }}</td><td class="report-number"><strong>{{ $rupiah($row->laba_kotor) }}</strong></td></tr>
                @empty<tr><td colspan="5" class="report-empty">Belum ada penjualan atau penyesuaian pada periode ini.</td></tr>@endforelse
            </tbody></table>
        </div>
        @if (!$print && $series->hasPages())<div class="report-pagination no-print">@include('components.pagination', ['paginator' => $series])</div>@endif
    </section>

    <section class="report-section" aria-labelledby="cost-heading">
        <div class="report-section-heading"><div><p class="report-section-kicker">05 / BIAYA</p><h2 id="cost-heading">Biaya tercatat</h2><p>Hanya biaya yang dimasukkan pada periode ini. Pembelian barang dagangan tidak dihitung sebagai biaya di sini agar HPP tidak dihitung dua kali.</p></div><a href="{{ route('reports.expenses.create') }}" class="report-inline-link no-print">+ Catat biaya</a></div>
        @if ($expenseCategories->isNotEmpty())
            <div class="report-category-list" aria-label="Ringkasan biaya per kategori">
                @foreach($expenseCategories as $category)<div><span>{{ $categories[$category->category] ?? $category->category }}</span><strong>{{ $rupiah($category->total) }}</strong></div>@endforeach
            </div>
        @endif
        <div class="report-table-wrap table-container" tabindex="0" role="region" aria-label="Tabel biaya tercatat, dapat digeser ke samping">
            <table data-server-table class="report-table report-table-cost"><thead><tr><th scope="col">Tanggal</th><th scope="col">Kategori</th><th scope="col">Keterangan</th><th scope="col" class="report-number">Jumlah</th>@unless($print)<th scope="col" class="no-print">Aksi</th>@endunless</tr></thead><tbody>
                @forelse($expenses as $expense)
                    <tr><td>{{ $expense->expense_date->format('d/m/Y') }}</td><td>{{ $categories[$expense->category] ?? $expense->category }}</td><td>{{ $expense->description }}</td><td class="report-number">{{ $rupiah($expense->amount) }}</td>@unless($print)<td class="no-print"><div class="report-row-actions"><a class="manager-action" href="{{ route('reports.expenses.edit', $expense) }}">Ubah</a><form method="POST" action="{{ route('reports.expenses.destroy', $expense) }}" data-expense-delete data-description="{{ $expense->description }}" data-amount="{{ $rupiah($expense->amount) }}">@csrf @method('DELETE')<button class="manager-action manager-action-danger" type="button" data-expense-delete-trigger>Hapus</button></form></div></td>@endunless</tr>
                @empty<tr><td colspan="{{ $print ? 4 : 5 }}" class="report-empty">Belum ada biaya tercatat pada periode ini.</td></tr>@endforelse
            </tbody></table>
        </div>
        @if (!$print && $expenses->hasPages())<div class="report-pagination no-print">@include('components.pagination', ['paginator' => $expenses])</div>@endif
    </section>
    <footer class="report-footer">Dicetak / dilihat {{ now()->format('d/m/Y H:i') }} · Data usaha toko, bukan laporan konsolidasi koperasi.</footer>
    @unless($print)
        <p class="report-error no-print" role="alert" hidden data-report-error></p>
        <dialog class="expense-dialog no-print" aria-labelledby="expense-dialog-title" aria-describedby="expense-dialog-description">
            <div class="expense-dialog-icon" aria-hidden="true">!</div><h2 id="expense-dialog-title">Hapus biaya ini?</h2>
            <p id="expense-dialog-description">Biaya akan dikeluarkan dari rekap dan hasil setelah biaya akan dihitung ulang.</p>
            <p class="expense-dialog-item" data-expense-dialog-item></p>
            <div class="expense-dialog-actions"><button type="button" class="btn-secondary" data-dialog-cancel>Batal</button><button type="button" class="manager-action manager-action-danger" data-dialog-confirm>Ya, hapus biaya</button></div>
        </dialog>
    @endunless
</div>
@endsection
@unless($print)
@push('scripts')<script src="{{ asset('js/complete-report.js') }}?v=1" defer></script>@endpush
@endunless
