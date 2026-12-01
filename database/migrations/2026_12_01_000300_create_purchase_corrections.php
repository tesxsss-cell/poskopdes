<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('Migrasi koreksi hanya diuji untuk MySQL/MariaDB dan SQLite.');
        }
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->enum('type', ['pembelian_masuk', 'penjualan_keluar', 'batal_posting', 'koreksi_penerimaan'])->change();
        });
        Schema::create('purchase_corrections', function (Blueprint $table) {
            $table->id();
            $table->string('code', 60)->unique();
            $table->foreignId('purchase_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('old_quantity');
            $table->unsignedInteger('new_quantity');
            $table->decimal('old_unit_cost', 18, 2);
            $table->decimal('new_unit_cost', 18, 2);
            $table->integer('stock_delta');
            $table->decimal('old_stock_avg', 18, 4);
            $table->decimal('new_stock_avg', 18, 4);
            $table->decimal('inventory_delta', 18, 2);
            $table->decimal('cogs_adjustment', 18, 2);
            $table->string('reason', 255);
            $table->json('calculation_snapshot');
            $table->timestamps();
            $table->index(['branch_id', 'created_at']);
        });
    }
    public function down(): void
    {
        throw new RuntimeException('Rollback diblokir untuk melindungi dokumen koreksi dan laporan.');
    }
};
