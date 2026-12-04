<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customers can sign in to the Expo app with their phone number. The password
 * is stored only as a bcrypt hash, and mobile_enabled blocks a sign-in without
 * deleting the customer (a customer may exist without ever creating an account).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('mobile_password')->nullable();
            $table->boolean('mobile_enabled')->default(false);
            $table->timestamp('mobile_last_login_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['mobile_password', 'mobile_enabled', 'mobile_last_login_at']);
        });
    }
};
