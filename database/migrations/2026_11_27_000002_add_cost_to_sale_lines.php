<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Reports computed profit from the product's current cost, so editing a cost
// today rewrote last month's profit. The unit cost is copied onto the line at
// sale time, like the price already is.
return new class extends Migration
{
    public function up(): void
    {
        foreach (['sale_lines', 'sale_return_lines'] as $table) {
            // A manual fix on the server may have added the column already.
            if (Schema::hasColumn($table, 'cost')) {
                continue;
            }
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->bigInteger('cost')->default(0)->after('price');
            });
        }
    }

    public function down(): void
    {
        foreach (['sale_lines', 'sale_return_lines'] as $table) {
            if (! Schema::hasColumn($table, 'cost')) {
                continue;
            }
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropColumn('cost');
            });
        }
    }
};
