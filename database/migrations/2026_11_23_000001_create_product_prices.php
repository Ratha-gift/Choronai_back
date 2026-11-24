<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// One selling price per product and price group. Warehouses carry a price
// group, so each shop area sells at its group's price; sales stay shared.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('product_id')->constrained('products')->cascadeOnDelete();
            // Price groups are stored by name, like warehouses.price_group.
            $table->string('price_group');
            $table->bigInteger('price')->default(0);
            $table->timestamps();
            $table->unique(['product_id', 'price_group']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_prices');
    }
};
