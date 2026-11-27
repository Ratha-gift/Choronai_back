<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Lines written before the cost snapshot existed carry 0, which the profit
// report reads as a zero cost (profit = revenue). Fill them with the product's
// current cost as the best available estimate. Only cost = 0 rows are touched,
// so running this twice changes nothing, and lines saved with a real cost are
// never overwritten.
return new class extends Migration
{
    public function up(): void
    {
        $costs = DB::table('products')->pluck('cost', 'id')->map(fn ($cost) => (int) round($cost));

        // A combo with no cost of its own costs the sum of its parts.
        $parts = [];
        foreach (DB::table('combo_items')->get() as $part) {
            $parts[$part->combo_id] = ($parts[$part->combo_id] ?? 0)
                + ($costs[$part->product_id] ?? 0) * (float) $part->quantity;
        }
        foreach ($parts as $comboId => $total) {
            if (($costs[$comboId] ?? 0) <= 0) {
                $costs[$comboId] = (int) round($total);
            }
        }

        foreach (['sale_lines', 'sale_return_lines'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($costs as $productId => $cost) {
                if ($cost <= 0) {
                    continue;
                }
                DB::table($table)->where('product_id', $productId)->where('cost', 0)->update(['cost' => $cost]);
            }
        }
    }

    public function down(): void
    {
        // Historical costs were never recorded; there is nothing to restore.
    }
};