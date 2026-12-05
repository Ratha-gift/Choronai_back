<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The "Stock below zero" review note lists every branch, warehouse and
 * product in Khmer and easily passes 255 characters, so Postgres refused
 * the whole sale commit (SQLSTATE 22001). The reason is free text; keep it
 * whole instead of truncating the warning.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->text('review_reason')->default('')->change();
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->string('review_reason')->default('')->change();
        });
    }
};
