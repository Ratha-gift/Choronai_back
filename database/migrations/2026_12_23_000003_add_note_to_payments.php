<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Sales → Add Payment has a Note box; keep that note with the payment.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('payments', 'note')) {
            return;
        }
        Schema::table('payments', function (Blueprint $table) {
            $table->text('note')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('payments', 'note')) {
            return;
        }
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('note');
        });
    }
};
