<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_rewards') && ! Schema::hasColumn('product_rewards', 'image')) {
            Schema::table('product_rewards', function (Blueprint $table) {
                $table->text('image')->default('');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('product_rewards') && Schema::hasColumn('product_rewards', 'image')) {
            Schema::table('product_rewards', function (Blueprint $table) {
                $table->dropColumn('image');
            });
        }
    }
};
