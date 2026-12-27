<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A stock adjustment line can move one batch to a new expiry (for example
// giving undated stock an expiry date) while also recording a counted change.
// The old expiry is kept so approval moves only that batch.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('stock_document_lines', 'expiry_changed')) {
            Schema::table('stock_document_lines', function (Blueprint $table) {
                $table->boolean('expiry_changed')->default(false);
            });
        }
        if (! Schema::hasColumn('stock_document_lines', 'previous_expiry')) {
            Schema::table('stock_document_lines', function (Blueprint $table) {
                $table->date('previous_expiry')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('stock_document_lines', 'previous_expiry')) {
            Schema::table('stock_document_lines', function (Blueprint $table) {
                $table->dropColumn('previous_expiry');
            });
        }
        if (Schema::hasColumn('stock_document_lines', 'expiry_changed')) {
            Schema::table('stock_document_lines', function (Blueprint $table) {
                $table->dropColumn('expiry_changed');
            });
        }
    }
};
