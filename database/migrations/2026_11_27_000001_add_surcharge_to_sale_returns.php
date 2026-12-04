<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A refund already stores the order discount / tax it shares and return
// shipping; the fee kept from the refund (surcharge) had nowhere to go.
return new class extends Migration
{
    public function up(): void
    {
        // A manual fix on the server may have added the column already; a
        // second migrate must not fail the deploy.
        if (Schema::hasColumn('sale_returns', 'surcharge')) {
            return;
        }
        Schema::table('sale_returns', function (Blueprint $table) {
            $table->bigInteger('surcharge')->default(0)->after('shipping');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('sale_returns', 'surcharge')) {
            return;
        }
        Schema::table('sale_returns', function (Blueprint $table) {
            $table->dropColumn('surcharge');
        });
    }
};
