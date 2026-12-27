<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\ProductReward;
use Illuminate\Support\Facades\DB;

class MobileCustomerAuthTest extends ApiTestCase
{
    private function member(): Customer
    {
        $customer = Customer::where('code', 'CUS0002')->firstOrFail();
        $customer->update(['mobile_password' => 'secret123', 'mobile_enabled' => true]);

        return $customer->refresh();
    }

    private function login(array $payload = [])
    {
        return $this->postJson('/api/v1/mobile/customer/login', [
            'phone' => '012 000 111',
            'password' => 'secret123',
            ...$payload,
        ]);
    }

    public function test_a_customer_signs_in_with_phone_and_sees_points_and_member_card(): void
    {
        $this->member();

        $response = $this->login()->assertOk()
            ->assertJsonPath('tokenType', 'Bearer')
            ->assertJsonPath('user.name', 'Sok Dara')
            ->assertJsonPath('user.points', 120)
            ->assertJsonPath('user.isMember', true)
            ->assertJsonPath('user.cardNo', '00002');

        $this->assertNotEmpty($response->json('token'));
        $this->assertSame(1, DB::table('personal_access_tokens')->count());
        $this->assertNotNull(Customer::where('code', 'CUS0002')->value('mobile_last_login_at'));

        // The app sends numbers with or without spaces and dashes.
        $token = $response->json('token');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/mobile/customer/me')
            ->assertOk()
            ->assertJsonPath('username', '012 000 111')
            ->assertJsonPath('points', 120);
    }

    public function test_a_customer_without_a_member_card_is_not_a_points_member(): void
    {
        $customer = Customer::create([
            'code' => 'CUS9001', 'name' => 'No Card', 'phone' => '010 999 888',
            'mobile_password' => 'secret123', 'mobile_enabled' => true,
        ]);

        $this->login(['phone' => '010-999-888'])->assertOk()
            ->assertJsonPath('user.isMember', false)
            ->assertJsonPath('user.cardNo', null)
            ->assertJsonPath('user.group', 'Customer');

        $this->assertTrue($customer->fresh()->mobile_enabled);
    }

    public function test_wrong_password_and_disabled_accounts_are_refused(): void
    {
        $this->member();

        $this->login(['password' => 'nope'])->assertStatus(422);

        Customer::where('code', 'CUS0002')->update(['mobile_enabled' => false]);
        $this->login()->assertForbidden();
    }

    public function test_a_new_password_or_disabling_ends_existing_phone_sessions(): void
    {
        $customer = $this->member();
        $token = $this->login()->json('token');

        $customer->update(['mobile_password' => 'newsecret']);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/mobile/customer/me')->assertUnauthorized();

        $token = $this->login(['password' => 'newsecret'])->json('token');
        $customer->update(['mobile_enabled' => false]);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/mobile/customer/me')->assertUnauthorized();
    }

    public function test_the_customer_app_reads_the_catalog_without_staff_fields(): void
    {
        $this->member();
        $token = $this->login()->json('token');

        $this->app['auth']->forgetGuards();
        $response = $this->withToken($token)->getJson('/api/v1/mobile/catalog')->assertOk();

        $this->assertNotEmpty($response->json('products.rows'));
        $this->assertNotEmpty($response->json('categories.rows'));
        $this->assertNotEmpty($response->json('currencies.rows'));

        // Only catalog fields: no cost, stock or suppliers.
        $product = $response->json('products.rows.0');
        $this->assertSame(['id', 'name', 'category', 'price', 'image', 'promotion'], array_keys($product));
    }

    public function test_the_customer_app_lists_all_product_rewards(): void
    {
        $this->member();
        $product = $this->product('MEAT-001');
        ProductReward::create([
            'code' => 'RW100', 'name' => 'Free beef', 'points' => 300,
            'product_id' => $product->id, 'quantity' => 2,
            'image' => '/api/backend/images/products/beef-reward.jpg',
        ]);
        ProductReward::create(['code' => 'RW101', 'name' => 'Not configured', 'points' => 50]);

        $token = $this->login()->json('token');
        $this->app['auth']->forgetGuards();
        $response = $this->withToken($token)->getJson('/api/v1/mobile/catalog')->assertOk();
        $rows = collect($response->json('rewards'))->keyBy('code');

        $this->assertCount(4, $rows);
        $this->assertSame('Free beef', $rows['RW100']['name']);
        $this->assertSame(300, $rows['RW100']['points']);
        $this->assertSame(2, $rows['RW100']['quantity']);
        $this->assertSame('/api/backend/images/products/beef-reward.jpg', $rows['RW100']['image']);
        $this->assertSame($product->id, $rows['RW100']['product']['id']);
        $this->assertSame('/products/beef.svg', $rows['RW100']['product']['image']);
        $this->assertSame('kg', $rows['RW100']['product']['unit']);
        $this->assertNull($rows['RW101']['image']);
        $this->assertNull($rows['RW101']['product']);
        $this->assertSame('Not configured', $rows['RW101']['name']);
    }

    public function test_customer_and_staff_tokens_cannot_use_each_others_routes(): void
    {
        $this->member();
        $customerToken = $this->login()->json('token');
        $staffToken = $this->postJson('/api/v1/mobile/login', [
            'username' => 'admin@example.com', 'password' => 'admin123',
        ])->json('token');

        $this->app['auth']->forgetGuards();
        $this->withToken($customerToken)->getJson('/api/v1/mobile/me')->assertForbidden();
        $this->withToken($customerToken)->getJson('/api/v1/frontend/workspace')->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withToken($staffToken)->getJson('/api/v1/mobile/customer/me')->assertForbidden();
        // App settings are shared by both sign-in kinds.
        $this->app['auth']->forgetGuards();
        $this->withToken($customerToken)->getJson('/api/v1/mobile/config')->assertOk();
    }
}
