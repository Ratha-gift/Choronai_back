<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per phone that allowed the app's notifications. The token comes from
 * Expo (FCM/APNs under it) and belongs to whoever was signed in when the app
 * registered it, staff or customer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('owner_type');
            $table->uuid('owner_id');
            $table->string('token', 255)->unique();
            $table->string('platform', 10)->default('unknown');
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
            $table->index(['owner_type', 'owner_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_tokens');
    }
};
