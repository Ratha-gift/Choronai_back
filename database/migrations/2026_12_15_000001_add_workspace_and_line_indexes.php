<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the queries the workspace snapshot, registers, reports and POS
 * run most often. PostgreSQL builds them CONCURRENTLY so a deploy never blocks
 * sales or stock writes while a large table is indexed.
 */
return new class extends Migration
{
    /**
     * CREATE INDEX CONCURRENTLY cannot run inside a transaction; Laravel skips
     * the migration transaction when this is false.
     */
    public $withinTransaction = false;

    /** name => [table, columns] */
    private const INDEXES = [
        'sale_lines_document_id_index' => ['sale_lines', ['document_id']],
        'sale_return_lines_document_id_index' => ['sale_return_lines', ['document_id']],
        'stock_document_lines_document_id_index' => ['stock_document_lines', ['document_id']],
        'payments_sale_id_index' => ['payments', ['sale_id']],
        'sale_returns_sale_id_index' => ['sale_returns', ['sale_id']],
        'sale_returns_register_id_index' => ['sale_returns', ['register_id']],
        'sale_returns_created_by_date_index' => ['sale_returns', ['created_by', 'date']],
        'sale_returns_warehouse_id_date_index' => ['sale_returns', ['warehouse_id', 'date']],
        'sales_register_id_index' => ['sales', ['register_id']],
        'sales_created_at_index' => ['sales', ['created_at']],
        'sales_warehouse_id_date_index' => ['sales', ['warehouse_id', 'date']],
        'sales_created_by_date_index' => ['sales', ['created_by', 'date']],
        'stock_documents_warehouse_id_kind_date_index' => ['stock_documents', ['warehouse_id', 'kind', 'date']],
        'stock_documents_to_warehouse_id_kind_date_index' => ['stock_documents', ['to_warehouse_id', 'kind', 'date']],
        'reward_entries_warehouse_id_created_at_index' => ['reward_entries', ['warehouse_id', 'created_at']],
        'reward_entries_sale_id_index' => ['reward_entries', ['sale_id']],
        'reward_entries_member_card_id_index' => ['reward_entries', ['member_card_id']],
        'stock_movements_product_id_warehouse_id_id_index' => ['stock_movements', ['product_id', 'warehouse_id', 'id']],
        'price_changes_product_id_at_index' => ['price_changes', ['product_id', 'at']],
    ];

    public function up(): void
    {
        $postgres = DB::getDriverName() === 'pgsql';

        foreach (self::INDEXES as $name => [$table, $columns]) {
            if ($this->hasIndex($table, $name)) {
                if (! $postgres || ! $this->indexIsInvalid($table, $name)) {
                    continue;
                }
                // A cancelled/failed concurrent build leaves an invalid index;
                // IF NOT EXISTS would otherwise skip it forever.
                DB::statement('DROP INDEX CONCURRENTLY IF EXISTS "'.$name.'"');
            }

            if ($postgres) {
                $columnList = implode(', ', array_map(fn (string $column) => '"'.$column.'"', $columns));
                DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS "'.$name.'" ON "'.$table.'" ('.$columnList.')');
            } else {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        $postgres = DB::getDriverName() === 'pgsql';

        foreach (array_reverse(self::INDEXES, true) as $name => [$table]) {
            if (! $this->hasIndex($table, $name)) {
                continue;
            }
            if ($postgres) {
                DB::statement('DROP INDEX CONCURRENTLY IF EXISTS "'.$name.'"');
            } else {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
            }
        }
    }

    private function hasIndex(string $table, string $name): bool
    {
        return collect(Schema::getIndexes($table))
            ->contains(fn (array $index) => ($index['name'] ?? null) === $name);
    }

    private function indexIsInvalid(string $table, string $name): bool
    {
        $row = DB::selectOne(
            'select i.indisvalid as valid
               from pg_index i
               join pg_class c on c.oid = i.indexrelid
               join pg_class t on t.oid = i.indrelid
              where c.relname = ?
                and t.relname = ?
                and t.relnamespace = (select oid from pg_namespace where nspname = current_schema())',
            [$name, $table]
        );

        return $row !== null && ! (bool) $row->valid;
    }
};
