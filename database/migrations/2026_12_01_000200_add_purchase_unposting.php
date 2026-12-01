<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // The application's configured drivers are MySQL and SQLite.
        if (! in_array(DB::getDriverName(), ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('Migrasi pembatalan posting hanya mendukung MySQL dan SQLite; uji migrasi untuk driver lain terlebih dahulu.');
        }
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->enum('type', ['pembelian_masuk', 'penjualan_keluar', 'batal_posting'])->change();
        });
        Schema::create('purchase_posting_cancellations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('reason', 255);
            $table->json('snapshot');
            $table->timestamp('created_at');
            $table->index(['purchase_id', 'id']);
        });
    }

    public function down(): void
    {
        // Do not drop audit data or reversal movements automatically.
        throw new RuntimeException('Rollback diblokir untuk melindungi riwayat audit pembatalan posting.');
    }
};
