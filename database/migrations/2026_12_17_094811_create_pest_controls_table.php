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
        Schema::create('pest_controls', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->string('area', 100)->nullable();
            $table->string('desc', 255)->nullable();
            // Nama file di S3/R2 (prefix pest-control/), bukan URL.
            $table->string('attachment')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pest_controls');
    }
};
