<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Online customer orders entered by online staff and fulfilled at a branch.
// Additive only: unpaid orders stay out of sales, stock and registers until
// the branch confirms payment, which creates the real Sale.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('online_orders')) {
            return;
        }

        Schema::create('online_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('reference')->unique();
            $table->foreignUuid('warehouse_id')->constrained('warehouses');
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('customer_name')->default('');
            $table->string('customer_phone')->default('');
            $table->string('channel')->default('online');
            $table->string('delivery_address')->default('');
            $table->string('house_no')->default('');
            $table->string('street_no')->default('');
            $table->text('note')->nullable();
            $table->json('items');
            $table->bigInteger('total')->default(0);
            $table->bigInteger('order_tax')->default(0);
            $table->bigInteger('discount')->default(0);
            $table->bigInteger('shipping')->default(0);
            $table->bigInteger('total_before_rounding')->default(0);
            $table->bigInteger('grand_total')->default(0);
            $table->string('status')->default('new');
            $table->json('warnings')->nullable();
            $table->timestamp('slip_printed_at')->nullable();
            $table->foreignUuid('slip_printed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('accepted_at')->nullable();
            $table->foreignUuid('ready_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('ready_at')->nullable();
            $table->foreignUuid('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason')->default('');
            $table->foreignUuid('sale_id')->nullable()->constrained('sales')->nullOnDelete();
            $table->timestamps();
            $table->index(['warehouse_id', 'status']);
            $table->index('status');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_orders');
    }
};
