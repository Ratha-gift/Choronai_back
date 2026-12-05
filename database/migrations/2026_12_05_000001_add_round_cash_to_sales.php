<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which sales were charged up to the 100 ៛ note. Only cash in riel rounds;
 * dollars, cards and bank transfers stay exact. Existing sales were charged
 * rounded, so they default to true.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('sales', 'round_cash')) {
            return;
        }
        Schema::table('sales', function (Blueprint $table) {
            $table->boolean('round_cash')->default(true)->after('rounding');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('sales', 'round_cash')) {
            return;
        }
        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn('round_cash');
        });
    }
};
