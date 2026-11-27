<?php

namespace Tests\Feature;

use App\Models\PriceGroup;
use App\Models\ProductPrice;

/**
 * A price group is stored by name on products, warehouses, customers and
 * product prices. Renaming a group that is still used would orphan those
 * rows, so the API refuses it; an unused group may still be renamed.
 */
class PriceGroupRenameTest extends ApiTestCase
{
    private function useGroup(string $name): void
    {
        ProductPrice::create([
            'product_id' => $this->product('MEAT-001')->id,
            'price_group' => $name,
            'price' => 5000,
        ]);
    }

    public function test_a_group_used_by_prices_cannot_be_renamed(): void
    {
        $group = PriceGroup::where('name', 'Default')->firstOrFail();
        $this->useGroup('Default');
        $this->actingAsUser('admin021');

        $this->patchJson("/api/v1/price-groups/{$group->id}", ['name' => 'Retail'])
            ->assertStatus(409);

        $this->assertSame('Default', $group->fresh()->name);
    }

    public function test_a_group_used_by_a_warehouse_cannot_be_renamed(): void
    {
        $this->actingAsUser('admin021');
        $group = $this->postJson('/api/v1/price-groups', ['name' => 'Seasonal'])->assertCreated();
        $this->warehouse('MAIN')->update(['price_group' => 'Seasonal']);

        $this->patchJson("/api/v1/price-groups/{$group->json('id')}", ['name' => 'Bulk'])
            ->assertStatus(409);

        $this->assertSame('Seasonal', PriceGroup::whereKey($group->json('id'))->value('name'));
    }

    public function test_an_unused_group_can_be_renamed(): void
    {
        $this->actingAsUser('admin021');
        $group = $this->postJson('/api/v1/price-groups', ['name' => 'Seasonal'])->assertCreated();

        $this->patchJson("/api/v1/price-groups/{$group->json('id')}", ['name' => 'Seasonal B'])
            ->assertOk();

        $this->assertSame('Seasonal B', PriceGroup::whereKey($group->json('id'))->value('name'));
    }

    /** Saving an unchanged row from the settings page must not fail. */
    public function test_the_same_name_is_still_saved_when_the_group_is_in_use(): void
    {
        $group = PriceGroup::where('name', 'Default')->firstOrFail();
        $this->useGroup('Default');
        $this->actingAsUser('admin021');

        $this->patchJson("/api/v1/price-groups/{$group->id}", ['name' => 'Default'])
            ->assertOk();
    }

    public function test_a_group_still_in_use_cannot_be_deleted(): void
    {
        $group = PriceGroup::where('name', 'Default')->firstOrFail();
        $this->useGroup('Default');
        $this->actingAsUser('admin021');

        $this->deleteJson("/api/v1/price-groups/{$group->id}")->assertStatus(409);

        $this->assertDatabaseHas('price_groups', ['id' => $group->id]);
    }
}
