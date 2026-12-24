<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\User;
use App\Models\UserGroup;

/**
 * Branch-limited user managers only see and change accounts inside their own
 * branch scope, and cannot assign accounts outside it.
 */
class UserBranchScopeTest extends ApiTestCase
{
    private function tree(): array
    {
        $company = Branch::create(['name' => 'Choronai Co', 'kind' => 'company']);
        $unit = Branch::create(['name' => 'Choronai Toub', 'kind' => 'unit', 'unit_type' => 'toub', 'parent_id' => $company->id]);
        $areaA = Branch::create(['name' => 'Kandal', 'kind' => 'area', 'area_type' => 'province', 'parent_id' => $unit->id]);
        $areaB = Branch::create(['name' => 'Phnom Penh', 'kind' => 'area', 'area_type' => 'phnom_penh', 'parent_id' => $unit->id]);
        $shopA = Branch::create(['name' => 'Shop A', 'kind' => 'branch', 'parent_id' => $areaA->id]);
        $shopB = Branch::create(['name' => 'Shop B', 'kind' => 'branch', 'parent_id' => $areaB->id]);

        return compact('company', 'unit', 'areaA', 'areaB', 'shopA', 'shopB');
    }

    private function makeSpace(): array
    {
        $tree = $this->tree();
        $managerGroup = UserGroup::create(['name' => 'branch-admin', 'description' => 'Branch admin', 'permissions' => [
            'users.view', 'users.add', 'users.edit', 'users.delete', 'sales.pos',
            'branches.'.$tree['areaA']->id,
        ]]);
        $helperGroup = UserGroup::create(['name' => 'helper', 'description' => 'Helper', 'permissions' => [
            'sales.pos', 'branches.'.$tree['areaA']->id,
        ]]);
        $manager = User::create([
            'first_name' => 'Branch', 'username' => 'branchadmin', 'password' => 'secret123',
            'group_id' => $managerGroup->id, 'branch' => 'Shop A',
        ]);
        User::create([
            'first_name' => 'Shop A', 'username' => 'shopa1', 'password' => 'secret123',
            'group_id' => $helperGroup->id, 'branch' => 'Shop A',
        ]);
        User::create([
            'first_name' => 'Shop B', 'username' => 'shopb1', 'password' => 'secret123',
            'group_id' => $helperGroup->id, 'branch' => 'Shop B',
        ]);

        return [...$tree, 'manager' => $manager, 'managerGroup' => $managerGroup, 'helperGroup' => $helperGroup];
    }

    public function test_branch_manager_only_lists_and_reads_users_inside_their_scope(): void
    {
        $this->makeSpace();
        $shopBUser = User::where('username', 'shopb1')->firstOrFail();
        $shopAUser = User::where('username', 'shopa1')->firstOrFail();

        $this->actingAsUser('branchadmin');
        $rows = $this->getJson('/api/v1/users')->assertOk()->json('rows');
        $usernames = array_column($rows, 'username');
        $this->assertContains('branchadmin', $usernames);
        $this->assertContains('shopa1', $usernames);
        $this->assertNotContains('shopb1', $usernames);

        $this->getJson("/api/v1/users/{$shopAUser->id}")->assertOk();
        $this->getJson("/api/v1/users/{$shopBUser->id}")->assertForbidden();
        $this->patchJson("/api/v1/users/{$shopBUser->id}", ['firstName' => 'Changed'])->assertForbidden();
        $this->putJson("/api/v1/users/{$shopBUser->id}/password", ['password' => 'secret456'])->assertForbidden();
        $this->deleteJson("/api/v1/users/{$shopBUser->id}")->assertForbidden();
        $this->assertSame('Shop B', $shopBUser->fresh()->branch);

        $workspace = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json('data');
        $workspaceUsernames = array_column($workspace['choronai-users-v1'], 'username');
        $this->assertNotContains('shopb1', $workspaceUsernames);
        $this->assertContains('shopa1', $workspaceUsernames);
    }

    public function test_branch_manager_cannot_assign_users_outside_their_scope_but_can_inside_a_ticked_area(): void
    {
        $space = $this->makeSpace();
        $this->actingAsUser('branchadmin');

        $this->postJson('/api/v1/users', [
            'firstName' => 'Far', 'username' => 'farbranch', 'password' => 'secret123',
            'groupId' => $space['helperGroup']->id, 'branch' => 'Shop B',
        ])->assertStatus(422);
        $this->postJson('/api/v1/users', [
            'firstName' => 'All', 'username' => 'allbranch', 'password' => 'secret123',
            'groupId' => $space['helperGroup']->id, 'branch' => '',
        ])->assertStatus(422);

        // The helper group ticks the Area (Kandal); Shop A below it is allowed.
        $this->postJson('/api/v1/users', [
            'firstName' => 'Inside', 'username' => 'insidebranch', 'password' => 'secret123',
            'groupId' => $space['helperGroup']->id, 'branch' => 'Shop A',
        ])->assertCreated();
        $this->assertDatabaseHas('users', ['username' => 'insidebranch', 'branch' => 'Shop A']);
    }

    public function test_branch_tick_on_an_area_allows_assigning_a_shop_below_it(): void
    {
        $space = $this->makeSpace();
        // Owner is unrestricted, so this isolates the group branch list rule.
        $this->actingAsUser('admin021');
        $helperGroup = $space['helperGroup'];
        $shopB = $space['shopB'];

        // Give the helper group only area A, then ask to put a user in Shop B.
        $this->patchJson('/api/v1/user-groups/'.$helperGroup->id, ['description' => 'Helper A'])->assertOk();
        $id = $this->postJson('/api/v1/users', [
            'firstName' => 'Below', 'username' => 'belowarea', 'password' => 'secret123',
            'groupId' => $helperGroup->id, 'branch' => 'Shop B',
        ])->assertStatus(422);
        $this->assertNull($id->json('id'));

        $this->postJson('/api/v1/users', [
            'firstName' => 'Below', 'username' => 'belowarea', 'password' => 'secret123',
            'groupId' => $helperGroup->id, 'branch' => 'Shop A',
        ])->assertCreated();
        $this->assertSame($space['shopA']->name, User::where('username', 'belowarea')->value('branch'));
        $this->assertNotSame($shopB->name, User::where('username', 'belowarea')->value('branch'));
    }

    public function test_see_all_branches_wins_over_a_specific_branch_list(): void
    {
        $space = $this->makeSpace();
        $allGroup = UserGroup::create(['name' => 'all-branch-helper', 'permissions' => [
            'sales.pos', 'branches.'.$space['areaA']->id, 'branches.all',
        ]]);

        $this->actingAsUser('admin021');
        $this->postJson('/api/v1/users', [
            'firstName' => 'Anywhere', 'username' => 'anywhere', 'password' => 'secret123',
            'groupId' => $allGroup->id, 'branch' => 'Shop B',
        ])->assertCreated();
        $this->assertDatabaseHas('users', ['username' => 'anywhere', 'branch' => 'Shop B']);
    }
}
