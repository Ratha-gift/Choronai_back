<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Company → unit (តូប / ហាង) → area (ខេត្ត / ភ្នំពេញ) → branch rows.
 * Existing branches keep kind 'branch' with no parent until they are moved
 * under an area in Settings → Branches.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            if (! Schema::hasColumn('branches', 'parent_id')) {
                $table->uuid('parent_id')->nullable()->index();
            }
            if (! Schema::hasColumn('branches', 'kind')) {
                $table->string('kind', 20)->default('branch')->index();
            }
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            if (Schema::hasColumn('branches', 'parent_id')) {
                $table->dropColumn('parent_id');
            }
            if (Schema::hasColumn('branches', 'kind')) {
                $table->dropColumn('kind');
            }
        });
    }
};
