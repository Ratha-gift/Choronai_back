<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Level 2 (Unit) assigns categories, products and prices to a Level 3 (Area).
// One row per area: the categories it may sell and its own price group.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('area_catalogs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('branch_id')->unique()->constrained('branches')->cascadeOnDelete();
            $table->string('price_group', 120)->default('');
            $table->json('categories')->nullable();
            $table->json('items')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('area_catalogs');
    }
};
