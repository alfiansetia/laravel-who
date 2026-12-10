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
        Schema::create('kargan_unit_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kargan_unit_id')->constrained('kargan_units')->onDelete('cascade');
            $table->string('sn', 200);
            $table->timestamps();
            $table->unique(['kargan_unit_id', 'sn']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('kargan_unit_items');
    }
};
