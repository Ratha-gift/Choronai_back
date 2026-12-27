<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A thrown-away Stock Issue line names the expiry batch it took out (even when
// that batch has no expiry), so accepting it deducts only that batch and the
// details/report keep showing which batch left the shop.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('stock_document_lines', 'batch_exact')) {
            Schema::table('stock_document_lines', function (Blueprint $table) {
                $table->boolean('batch_exact')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('stock_document_lines', 'batch_exact')) {
            Schema::table('stock_document_lines', function (Blueprint $table) {
                $table->dropColumn('batch_exact');
            });
        }
    }
};
