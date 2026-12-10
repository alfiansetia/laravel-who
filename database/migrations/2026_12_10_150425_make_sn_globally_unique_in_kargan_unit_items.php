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
        Schema::table('kargan_unit_items', function (Blueprint $table) {
            // SN kartu garansi unik global (tidak boleh dobel antar unit).
            // Index polos dulu agar FK kargan_unit_id tetap terpenuhi
            // setelah unique komposit dihapus (MySQL menolak drop tanpa itu).
            $table->index('kargan_unit_id');
            $table->dropUnique(['kargan_unit_id', 'sn']);
            $table->unique('sn');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('kargan_unit_items', function (Blueprint $table) {
            $table->dropUnique(['sn']);
            $table->unique(['kargan_unit_id', 'sn']);
        });
    }
};
