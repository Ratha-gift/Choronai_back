<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which expiry batches a sale line consumed (FEFO), so reports and refunds
 * can work per batch. A line can span several batches; each entry is
 * {expiry: "Y-m-d"|null, quantity: number}.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['sale_lines', 'sale_return_lines'] as $table) {
            if (Schema::hasColumn($table, 'expiries')) {
                continue;
            }
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->json('expiries')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['sale_lines', 'sale_return_lines'] as $table) {
            if (! Schema::hasColumn($table, 'expiries')) {
                continue;
            }
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropColumn('expiries');
            });
        }
    }
};
