<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Models\UserGroup;
use App\Models\Warehouse;

/**
 * Correcting a posted invoice: the owner and groups with "Edit Sales" may fix
 * the items and the invoice details (date, reference, warehouse, document),
 * and every changed field is logged with who did it.
 */
class SaleEditTest extends ApiTestCase
{
    /** Sells 5 kg of beef at Central and returns [id, reference, product, total]. */
    private function sold(): array
    {
        $this->actingAsUser('cashier01');
        $this->openRegister('CEN');
        $beef = $this->product('MEAT-001');
        $sale = $this->sell('MEAT-001', 5)->assertCreated();

        return [$sale->json('id'), $sale->json('reference'), $beef, 5 * $beef->price];
    }

    private function body(Product $product, float $quantity, float $total, array $extra = []): array
    {
        return [
            'items' => [['productId' => $product->id, 'quantity' => $quantity, 'price' => $product->price]],
            'payment' => ['method' => 'Cash', 'tenderedRiel' => $total],
            ...$extra,
        ];
    }

    public function test_owner_can_change_date_reference_warehouse_and_document(): void
    {
        [$id, $reference, $beef, $total] = $this->sold();
        $this->assertSame(25.0, $this->stock('MEAT-001', 'CEN'));

        $owner = $this->actingAsUser('admin021');
        $this->putJson("/api/v1/sales/{$id}", $this->body($beef, 5, $total, [
            'date' => '2026-11-20T09:30:00Z',
            'reference' => 'SALE/2026/11/0009',
            'warehouseId' => $this->warehouse('MAIN')->id,
            'attachment' => 'invoice-0009.pdf',
        ]))->assertOk()
            ->assertJsonPath('reference', 'SALE/2026/11/0009')
            ->assertJsonPath('warehouse', 'Main warehouse')
            ->assertJsonPath('attachment', 'invoice-0009.pdf');

        // Stock follows the invoice: back to Central, out of Main.
        $this->assertSame(30.0, $this->stock('MEAT-001', 'CEN'));
        $this->assertSame(65.0, $this->stock('MEAT-001', 'MAIN'));
        // It leaves the old cashier shift; the owner has no open till at Main.
        $this->assertNull(Sale::find($id)->register_id);

        // The audit names the changed fields, with readable values.
        $this->assertSame(1, AuditLog::where('entity_id', $id)->where('action', 'update')->count());
        $row = AuditLog::where('entity_id', $id)->where('action', 'update')->latest('id')->first();
        $this->assertSame($owner->id, $row->user_id);
        $this->assertSame($reference, $row->before['reference']);
        $this->assertSame('SALE/2026/11/0009', $row->after['reference']);
        $this->assertSame('Central branch', $row->before['warehouse']);
        $this->assertSame('Main warehouse', $row->after['warehouse']);
        $this->assertSame('invoice-0009.pdf', $row->after['attachment']);
        $this->assertSame('2026-11-20 09:30', $row->after['date']);
        // Unchanged values are not logged.
        $this->assertArrayNotHasKey('grand_total', $row->after);
        $this->assertArrayNotHasKey('paid', $row->after);
    }

    public function test_admin_with_sales_edit_can_correct_a_posted_sale(): void
    {
        [$id, , $beef, $total] = $this->sold();

        $group = UserGroup::create(['name' => 'admin', 'description' => 'Admin', 'permissions' => ['sales.edit', 'sales.view']]);
        User::create(['first_name' => 'Ad', 'username' => 'admin3', 'password' => 'secret123', 'group_id' => $group->id]);
        $this->actingAsUser('admin3');

        $this->putJson("/api/v1/sales/{$id}", $this->body($beef, 5, $total, [
            'date' => '2026-11-19T16:45:00Z',
            'attachment' => 'corrected.pdf',
        ]))->assertOk()
            ->assertJsonPath('attachment', 'corrected.pdf');

        $row = AuditLog::where('entity_id', $id)->where('action', 'update')->latest('id')->first();
        $this->assertSame('2026-11-19 16:45', $row->after['date']);
        $this->assertSame('corrected.pdf', $row->after['attachment']);
    }

    public function test_staff_without_sales_edit_cannot_correct_a_posted_sale(): void
    {
        [$id, $reference, $beef, $total] = $this->sold();

        $this->actingAsUser('cashier01');
        $this->putJson("/api/v1/sales/{$id}", $this->body($beef, 5, $total, [
            'reference' => 'HACKED',
        ]))->assertForbidden();

        $this->assertSame($reference, Sale::find($id)->reference);
    }

    public function test_a_branch_limited_admin_cannot_correct_another_branch_sale(): void
    {
        [$id, $reference, $beef, $total] = $this->sold(); // rung up at Central

        $branch = Branch::create(['name' => 'Takeov']);
        $own = Warehouse::create(['code' => 'TKV', 'name' => 'Takeov warehouse', 'type' => 'branch', 'branch_id' => $branch->id]);
        $group = UserGroup::create(['name' => 'branch-admin', 'description' => 'Branch admin', 'permissions' => ['sales.edit', 'sales.view']]);
        User::create(['first_name' => 'Br', 'username' => 'admin4', 'password' => 'secret123', 'group_id' => $group->id, 'branch' => 'Takeov']);
        $this->actingAsUser('admin4');

        // Touching the Central invoice, or moving it into their own branch, is refused.
        $this->putJson("/api/v1/sales/{$id}", $this->body($beef, 5, $total, [
            'reference' => 'SALE/2026/11/0010',
        ]))->assertForbidden();
        $this->putJson("/api/v1/sales/{$id}", $this->body($beef, 5, $total, [
            'warehouseId' => $own->id,
        ]))->assertForbidden();

        $sale = Sale::find($id);
        $this->assertSame($reference, $sale->reference);
        $this->assertSame($this->warehouse('CEN')->id, $sale->warehouse_id);
    }

    public function test_a_new_reference_must_not_clash_with_another_sale(): void
    {
        [, $firstReference, $beef, $total] = $this->sold();
        $second = $this->sell('MEAT-001', 1)->assertCreated()->json('id');

        $this->actingAsUser('admin021');
        $this->putJson("/api/v1/sales/{$second}", $this->body($beef, 1, $beef->price, [
            'reference' => $firstReference,
        ]))->assertStatus(422)->assertJsonValidationErrors('reference');
    }

    public function test_a_sale_with_a_linked_return_stays_locked(): void
    {
        [$id, , $beef, $total] = $this->sold();
        $this->postJson('/api/v1/sale-returns', [
            'sale_id' => $id, 'warehouse_id' => $this->warehouse('CEN')->id,
            'items' => [['product_id' => $beef->id, 'quantity' => 1, 'price' => $beef->price]],
        ])->assertCreated();

        $this->actingAsUser('admin021');
        $this->putJson("/api/v1/sales/{$id}", $this->body($beef, 5, $total, [
            'attachment' => 'late.pdf',
        ]))->assertStatus(409);
    }
}
