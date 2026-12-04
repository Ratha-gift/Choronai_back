<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Cash is rounded to the 100 ៛ note: the charge goes up, the change goes
// down. Both the raw and the rounded amounts are kept so the audit trail
// shows exactly what was charged, handed over and given back.
return new class extends Migration
{
    public function up(): void
    {
        $columns = [
            'total_before_rounding' => fn (Blueprint $blueprint) => $blueprint->bigInteger('total_before_rounding')->default(0)->after('shipping'),
            'rounding' => fn (Blueprint $blueprint) => $blueprint->integer('rounding')->default(0)->after('total_before_rounding'),
            'change_before_rounding' => fn (Blueprint $blueprint) => $blueprint->bigInteger('change_before_rounding')->default(0)->after('paid'),
            'change_due' => fn (Blueprint $blueprint) => $blueprint->bigInteger('change_due')->default(0)->after('change_before_rounding'),
        ];

        foreach ($columns as $name => $add) {
            // A manual fix on the server may have added the column already.
            if (Schema::hasColumn('sales', $name)) {
                continue;
            }
            Schema::table('sales', fn (Blueprint $blueprint) => $add($blueprint));
        }

        // Sales saved before this change were charged without rounding: their
        // stored total is already the raw one.
        DB::table('sales')
            ->where('total_before_rounding', 0)
            ->where('grand_total', '>', 0)
            ->update(['total_before_rounding' => DB::raw('grand_total')]);
    }

    public function down(): void
    {
        // Additive columns stay: the sales history keeps its audit values.
    }
};