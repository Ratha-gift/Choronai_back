<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offline product photos are kept as base64 data URLs in the browser and
 * synced later. The image column was varchar(255), so Postgres rejected the
 * whole product commit (SQLSTATE 22001) and the browser stayed pending.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('products') && Schema::hasColumn('products', 'image')
            && Schema::getColumnType('products', 'image') !== 'text') {
            Schema::table('products', function (Blueprint $table) {
                $table->text('image')->default('')->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('products') && Schema::hasColumn('products', 'image')
            && Schema::getColumnType('products', 'image') !== 'string') {
            Schema::table('products', function (Blueprint $table) {
                $table->string('image')->default('')->change();
            });
        }
    }
};
