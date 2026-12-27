<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Level 3 (area) comes in two types: a province or Phnom Penh. Nullable so
 * existing rows stay valid until each area is given its type.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            if (! Schema::hasColumn('branches', 'area_type')) {
                $table->string('area_type', 20)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            if (Schema::hasColumn('branches', 'area_type')) {
                $table->dropColumn('area_type');
            }
        });
    }
};
