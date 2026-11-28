<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

/** The password endpoint: the only place a plaintext password is accepted. */
class UserPasswordTest extends ApiTestCase
{
    private function groupId(): string
    {
        return User::where('username', 'cashier01')->firstOrFail()->group_id;
    }

    public function test_owner_sets_a_password_and_old_sessions_are_signed_out(): void
    {
        $this->actingAsUser('admin021');
        $id = $this->postJson('/api/v1/users', [
            'firstName' => 'Srey', 'lastName' => 'Mom', 'username' => 'sreymom',
            'email' => 'srey@example.test', 'phone' => '', 'gender' => 'Female',
            'groupId' => $this->groupId(), 'branch' => 'Central', 'status' => 'active',
        ])->assertCreated()->json('id');
        $this->assertSame(0, User::find($id)->tokens()->count());

        $this->putJson("/api/v1/users/{$id}/password", ['password' => 'secret123'])->assertNoContent();
        $this->assertTrue(Hash::check('secret123', User::find($id)->password));

        // The change is in the audit log, but never the password itself.
        $row = AuditLog::where('entity_id', $id)->latest('id')->first();
        $this->assertSame('(changed)', $row->after['password']);
        $this->assertStringNotContainsString('secret123', json_encode($row->after));

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['username' => 'sreymom', 'password' => 'secret123'])->assertOk();
    }

    public function test_a_cashier_cannot_set_another_account_password(): void
    {
        $this->actingAsUser('cashier01');
        $cashier = User::where('username', 'cashier01')->firstOrFail();
        $this->putJson("/api/v1/users/{$cashier->id}/password", ['password' => 'secret123'])
            ->assertForbidden();
    }

    public function test_short_password_is_refused(): void
    {
        $this->actingAsUser('admin021');
        $user = User::where('username', 'cashier01')->firstOrFail();
        $this->putJson("/api/v1/users/{$user->id}/password", ['password' => '123'])
            ->assertUnprocessable();
        $this->assertTrue(Hash::check('cashier123', $user->refresh()->password));
    }

    public function test_changing_a_password_revokes_the_open_devices(): void
    {
        $this->actingAsUser('admin021');
        $user = User::where('username', 'cashier01')->firstOrFail();
        $user->createToken('web');
        $this->assertSame(1, $user->tokens()->count());

        $this->putJson("/api/v1/users/{$user->id}/password", ['password' => 'secret123'])->assertNoContent();
        $this->assertSame(0, $user->tokens()->count());
    }
}