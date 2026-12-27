<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use Illuminate\Support\Str;

/** Product categories and the organization tree must stay valid after edits and deletes. */
class TreeIntegrityTest extends ApiTestCase
{
    public function test_a_category_cannot_be_its_own_parent_or_under_its_subcategory(): void
    {
        $this->actingAsUser('admin021');
        $parentId = (string) Str::uuid();
        $childId = (string) Str::uuid();

        $this->postJson('/api/v1/categories', [
            'id' => $parentId, 'code' => 'T_PARENT', 'name' => 'Tree Parent', 'parent' => 'Tree Parent',
        ])->assertStatus(422);
        $this->assertDatabaseMissing('categories', ['id' => $parentId]);

        $this->postJson('/api/v1/categories', [
            'id' => $parentId, 'code' => 'T_PARENT', 'name' => 'Tree Parent', 'parent' => '',
        ])->assertCreated();
        $this->postJson('/api/v1/categories', [
            'id' => $childId, 'code' => 'T_CHILD', 'name' => 'Tree Child', 'parent' => 'Tree Parent',
        ])->assertCreated();

        $this->patchJson("/api/v1/categories/{$parentId}", ['parent' => 'Tree Child'])->assertStatus(422);
        $this->assertDatabaseHas('categories', ['id' => $parentId, 'parent' => '']);
        $this->patchJson("/api/v1/categories/{$parentId}", ['parent' => 'Tree Parent'])->assertStatus(422);

        $this->deleteJson("/api/v1/categories/{$parentId}")->assertStatus(409);
        $this->deleteJson("/api/v1/categories/{$childId}")->assertNoContent();
        $this->deleteJson("/api/v1/categories/{$parentId}")->assertNoContent();
    }

    public function test_renaming_a_category_updates_its_subcategories(): void
    {
        $parent = Category::create(['code' => 'T_REN', 'name' => 'Old Parent', 'parent' => '']);
        $child = Category::create(['code' => 'T_REN_CHILD', 'name' => 'Child', 'parent' => 'Old Parent']);

        $this->actingAsUser('admin021');
        $this->patchJson("/api/v1/categories/{$parent->id}", ['name' => 'New Parent'])->assertOk();

        $this->assertDatabaseHas('categories', ['id' => $child->id, 'parent' => 'New Parent']);
        $this->deleteJson("/api/v1/categories/{$child->id}")->assertNoContent();
        $this->deleteJson("/api/v1/categories/{$parent->id}")->assertNoContent();
    }

    public function test_an_organization_node_with_children_cannot_be_deleted(): void
    {
        $company = Branch::create(['name' => 'Tree Co', 'kind' => 'company']);
        $unit = Branch::create(['name' => 'Tree Unit', 'kind' => 'unit', 'unit_type' => 'toub', 'parent_id' => $company->id]);

        $this->actingAsUser('admin021');
        $this->deleteJson("/api/v1/branches/{$company->id}")->assertStatus(409);
        $this->assertDatabaseHas('branches', ['id' => $company->id]);

        $this->deleteJson("/api/v1/branches/{$unit->id}")->assertNoContent();
        $this->deleteJson("/api/v1/branches/{$company->id}")->assertNoContent();
    }

    public function test_a_branch_with_warehouse_or_staff_cannot_be_deleted(): void
    {
        $company = Branch::create(['name' => 'Tree Co', 'kind' => 'company']);
        $unit = Branch::create(['name' => 'Tree Unit', 'kind' => 'unit', 'unit_type' => 'shop', 'parent_id' => $company->id]);
        $area = Branch::create(['name' => 'Tree Area', 'kind' => 'area', 'area_type' => 'province', 'parent_id' => $unit->id]);
        $branch = Branch::create(['name' => 'Tree Shop', 'kind' => 'branch', 'parent_id' => $area->id]);
        $warehouse = \App\Models\Warehouse::create([
            'code' => 'TWS', 'name' => 'Tree Shop warehouse', 'type' => 'branch', 'branch_id' => $branch->id,
        ]);

        $this->actingAsUser('admin021');
        $this->deleteJson("/api/v1/branches/{$branch->id}")->assertStatus(409);
        \App\Models\User::where('username', 'cashier01')->update(['branch' => 'Tree Shop']);
        $warehouse->delete();
        $this->deleteJson("/api/v1/branches/{$branch->id}")->assertStatus(409);

        \App\Models\User::where('username', 'cashier01')->update(['branch' => 'Central']);
        $this->deleteJson("/api/v1/branches/{$branch->id}")->assertNoContent();
        $this->deleteJson("/api/v1/branches/{$area->id}")->assertNoContent();
        $this->deleteJson("/api/v1/branches/{$unit->id}")->assertNoContent();
        $this->deleteJson("/api/v1/branches/{$company->id}")->assertNoContent();
    }
}
