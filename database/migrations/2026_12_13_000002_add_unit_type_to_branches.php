<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Level 2 (unit) comes in two types: Toub (stall) and Shop. Nullable so
 * existing rows stay valid until each unit is given its type.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            if (! Schema::hasColumn('branches', 'unit_type')) {
                $table->string('unit_type', 10)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            if (Schema::hasColumn('branches', 'unit_type')) {
                $table->dropColumn('unit_type');
            }
        });
    }
};
