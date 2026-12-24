<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The Return Sale form has an "Attach Document" box; keep the file name on the
// refund too so it is not silently dropped.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('sale_returns', 'attachment')) {
            return;
        }
        Schema::table('sale_returns', function (Blueprint $table) {
            $table->string('attachment')->default('');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('sale_returns', 'attachment')) {
            return;
        }
        Schema::table('sale_returns', function (Blueprint $table) {
            $table->dropColumn('attachment');
        });
    }
};
