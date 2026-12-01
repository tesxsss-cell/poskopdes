<?php
namespace App\Enums;
enum StockMovementType: string
{
    case PembelianMasuk = 'pembelian_masuk';
    case PenjualanKeluar = 'penjualan_keluar';
    case BatalPosting = 'batal_posting';
    case KoreksiPenerimaan = 'koreksi_penerimaan';
    public function label(): string
    {
        return match ($this) {
            self::PembelianMasuk => 'Penerimaan barang',
            self::PenjualanKeluar => 'Penjualan',
            self::BatalPosting => 'Pembatalan posting penerimaan',
            self::KoreksiPenerimaan => 'Koreksi penerimaan',
        };
    }
    public function isIncoming(): bool { return $this === self::PembelianMasuk; }
}
