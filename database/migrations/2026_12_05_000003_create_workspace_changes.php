<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per collection (and row, when known) a commit changed, so a browser
 * can ask for what changed since its revision instead of the whole workspace.
 * Rows are pruned after the retention window (see workspace:prune).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspace_changes', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('revision');
            $table->string('collection');
            // Null for `full`: the whole collection changed (settings, points).
            $table->string('row_id')->nullable();
            $table->string('op', 10); // upsert | remove | full
            $table->timestamp('created_at');
            $table->index(['revision']);
            $table->index(['created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_changes');
    }
};
