<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The audit pages read the newest rows first (order by created_at, id), and
 * one record's history by entity_id. Without these indexes PostgreSQL sorts
 * the whole log on every poll.
 */
return new class extends Migration
{
    /** name => columns */
    private const INDEXES = [
        'audit_logs_created_at_id_index' => ['created_at', 'id'],
        'audit_logs_entity_id_created_at_index' => ['entity_id', 'created_at'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $columns) {
            if ($this->hasIndex($name)) {
                continue;
            }
            Schema::table('audit_logs', function (Blueprint $table) use ($columns, $name) {
                $table->index($columns, $name);
            });
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            if (! $this->hasIndex($name)) {
                continue;
            }
            Schema::table('audit_logs', function (Blueprint $table) use ($name) {
                $table->dropIndex($name);
            });
        }
    }

    private function hasIndex(string $name): bool
    {
        return collect(Schema::getIndexes('audit_logs'))
            ->contains(fn (array $index) => ($index['name'] ?? null) === $name);
    }
};
