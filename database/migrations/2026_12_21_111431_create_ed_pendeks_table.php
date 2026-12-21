<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('ed_pendeks', function (Blueprint $table) {
            $table->id();
            $table->date('report_date'); // batch minggu laporan, mis. 2026-12-07

            // Relasi ke master produk: boleh kosong untuk item manual yang belum ada di products.
            $table->foreignId('product_id')
                ->nullable()
                ->constrained('products')
                ->nullOnDelete()
                ->cascadeOnUpdate();

            // Snapshot kode & nama produk (diisi otomatis dari products bila terhubung,
            // atau diketik manual bila product_id kosong).
            $table->string('item_code', 100);
            $table->text('description')->nullable();

            // Kode unit induk bila produk ini berada di dalam unit lain, mis. "DJO.15-1205".
            // Bukan FK: dicocokkan manual ke products.code nantinya, jadi boleh terisi
            // walau produk induknya belum ada di DB.
            $table->string('parent_code', 100)->nullable();

            $table->string('lot_number', 100);
            // ED format bulan-saja disimpan sebagai tanggal terakhir bulan tsb,
            // mis. 2027.01 -> 2027-01-31; tampilan cetak tetap YYYY.MM lewat flag di bawah.
            $table->date('expiry_date')->nullable();
            $table->boolean('expiry_is_month_only')->default(false);

            $table->unsignedInteger('qty')->default(0);
            $table->string('remark')->nullable(); // manual, mis. "On Proses Repack"

            $table->timestamps();

            $table->index('report_date');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ed_pendeks');
    }
};
