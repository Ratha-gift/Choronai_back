<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Each returned line says whether its goods go back into stock (spoiled meat
// does not). The old single `restock` flag stays as the all-lines summary.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('sale_return_lines', 'return_stock')) {
            return;
        }
        Schema::table('sale_return_lines', function (Blueprint $table) {
            $table->boolean('return_stock')->default(true);
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('sale_return_lines', 'return_stock')) {
            return;
        }
        Schema::table('sale_return_lines', function (Blueprint $table) {
            $table->dropColumn('return_stock');
        });
    }
};
