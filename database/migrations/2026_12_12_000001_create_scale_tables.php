<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Label scale (Rongta RLS1000/1100 and similar): one device row per scale and
// a job queue the branch bridge pulls over HTTPS. Additive only.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scale_devices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('branch')->default('');
            // tcp = Ethernet (scale is on the branch LAN), rs232 = serial cable.
            $table->string('protocol')->default('tcp');
            $table->string('host')->default('');
            $table->unsignedInteger('port')->nullable();
            $table->string('com_port')->default('');
            $table->unsignedInteger('baud')->default(9600);
            $table->boolean('enabled')->default(true);
            // One-time pairing code shown in Settings; the bridge trades it
            // for a token (only the hash is stored).
            $table->string('pairing_code')->nullable();
            $table->timestamp('pairing_expires_at')->nullable();
            $table->string('token_hash')->nullable()->index();
            $table->timestamp('last_seen_at')->nullable();
            $table->string('last_error')->nullable();
            $table->timestamps();
        });

        Schema::create('scale_jobs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('device_id');
            $table->foreign('device_id')->references('id')->on('scale_devices')->cascadeOnDelete();
            // plu = product/price update; weigh_log = label history from the scale.
            $table->string('kind')->default('plu');
            $table->json('payload');
            $table->string('status')->default('pending'); // pending | sent | done | failed
            $table->unsignedInteger('attempts')->default(0);
            $table->string('error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('done_at')->nullable();
            $table->timestamps();
            $table->index(['device_id', 'status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scale_jobs');
        Schema::dropIfExists('scale_devices');
    }
};