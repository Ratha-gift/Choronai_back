<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Schema;

class DatabaseIndexesTest extends ApiTestCase
{
    public function test_hot_path_indexes_exist_and_migration_is_idempotent(): void
    {
        $expected = [
            'sale_lines' => ['sale_lines_document_id_index'],
            'sale_return_lines' => ['sale_return_lines_document_id_index'],
            'stock_document_lines' => ['stock_document_lines_document_id_index'],
            'payments' => ['payments_sale_id_index'],
            'sale_returns' => ['sale_returns_sale_id_index', 'sale_returns_register_id_index', 'sale_returns_warehouse_id_date_index'],
            'sales' => ['sales_register_id_index', 'sales_created_at_index', 'sales_warehouse_id_date_index'],
            'stock_documents' => ['stock_documents_warehouse_id_kind_date_index', 'stock_documents_to_warehouse_id_kind_date_index'],
            'reward_entries' => ['reward_entries_warehouse_id_created_at_index', 'reward_entries_sale_id_index', 'reward_entries_member_card_id_index'],
            'stock_movements' => ['stock_movements_product_id_warehouse_id_id_index'],
        ];

        $migration = require database_path('migrations/2026_12_15_000001_add_workspace_and_line_indexes.php');
        $migration->up();

        foreach ($expected as $table => $names) {
            $existing = collect(Schema::getIndexes($table))->pluck('name')->all();
            foreach ($names as $name) {
                $this->assertContains($name, $existing, "Missing index {$name} on {$table}");
            }
        }
    }
}
