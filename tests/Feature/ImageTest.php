<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ImageTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Pretend R2 is configured, with a fake disk instead of Cloudflare.
        config([
            'filesystems.disks.r2.bucket' => 'choronai-pos',
            'filesystems.disks.r2.key' => 'test-key',
            'filesystems.disks.r2.url' => null,
        ]);
        Storage::fake('r2');
    }

    /** A real 1×1 PNG (the test container has no GD to draw one). */
    private function png(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg=='
        ));
    }

    public function test_product_image_is_stored_in_r2_and_served_by_the_api(): void
    {
        $this->actingAsUser('admin021');
        $response = $this->post('/api/v1/uploads/images', [
            'folder' => 'products',
            'image' => $this->png('beef.png'),
        ], ['Accept' => 'application/json'])->assertCreated();

        $path = $response->json('path');
        $this->assertMatchesRegularExpression('#^products/[0-9a-f-]{36}\.png$#', $path);
        $this->assertSame('images/'.$path, $response->json('url'));
        Storage::disk('r2')->assertExists($path);

        $this->get('/api/v1/images/'.$path)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get('/api/v1/images/products/../secret.jpg')->assertNotFound();
    }

    public function test_upload_rules(): void
    {
        $this->post('/api/v1/uploads/images', [], ['Accept' => 'application/json'])->assertUnauthorized();

        $this->actingAsUser('admin021');
        $this->post('/api/v1/uploads/images', [
            'folder' => 'somewhere',
            'image' => $this->png('a.jpg'),
        ], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->post('/api/v1/uploads/images', [
            'folder' => 'products',
            'image' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        // A cashier cannot add product photos, but can change their own profile photo.
        $this->actingAsUser('cashier01');
        $this->post('/api/v1/uploads/images', [
            'folder' => 'products',
            'image' => $this->png('a.jpg'),
        ], ['Accept' => 'application/json'])->assertForbidden();
        $this->post('/api/v1/uploads/images', [
            'folder' => 'user-profile',
            'image' => $this->png('me.png'),
        ], ['Accept' => 'application/json'])->assertCreated();
    }

    public function test_replaced_product_photo_is_deleted_from_r2(): void
    {
        $this->actingAsUser('admin021');
        $upload = fn () => $this->post('/api/v1/uploads/images', [
            'folder' => 'products',
            'image' => $this->png('p.jpg'),
        ], ['Accept' => 'application/json'])->json('path');
        $old = $upload();
        $new = $upload();
        $product = $this->product('MEAT-001');

        $this->patchJson("/api/v1/products/{$product->id}", ['image' => '/api/backend/images/'.$old])->assertOk();
        $this->patchJson("/api/v1/products/{$product->id}", ['image' => '/api/backend/images/'.$new])->assertOk();

        Storage::disk('r2')->assertMissing($old);
        Storage::disk('r2')->assertExists($new);
    }

    public function test_a_data_url_product_photo_is_moved_to_r2_when_the_product_is_saved(): void
    {
        $this->actingAsUser('admin021');
        $product = $this->product('MEAT-001');
        $image = 'data:image/png;base64,'.base64_encode(base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg=='
        ));

        $this->patchJson("/api/v1/products/{$product->id}", ['image' => $image])->assertOk();
        $saved = $product->fresh()->image;
        $this->assertMatchesRegularExpression('#^/api/backend/images/products/[0-9a-f-]{36}\.png$#', $saved);
        Storage::disk('r2')->assertExists(substr($saved, strlen('/api/backend/images/')));
    }

    public function test_an_unreadable_data_url_product_photo_keeps_the_fallback(): void
    {
        $this->actingAsUser('admin021');
        $product = $this->product('MEAT-001');
        $image = 'data:image/jpeg;base64,'.str_repeat('A', 500);

        $this->patchJson("/api/v1/products/{$product->id}", ['image' => $image])->assertOk();
        $this->assertSame($image, $product->fresh()->image);
    }

    public function test_a_workspace_product_commit_stores_inline_images_in_r2(): void
    {
        $this->actingAsUser('admin021');
        $snapshot = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $id = (string) Str::uuid();
        $image = 'data:image/png;base64,'.base64_encode(base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg=='
        ));
        $rows = $snapshot['data']['choronai-next-catalog-v1'];
        $rows[] = [
            'id' => $id, 'sku' => 'IMG-001', 'name' => 'Photo product', 'type' => 'standard',
            'category' => 'fish', 'unit' => 'kg', 'price' => 1000, 'cost' => 0,
            'alertQuantity' => 0, 'image' => $image, 'gallery' => [$image],
            'quantity' => 0, 'stockByLocation' => [],
        ];

        $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(),
            'revision' => $snapshot['revision'],
            'changes' => ['choronai-next-catalog-v1' => $rows],
        ])->assertOk();

        $saved = $this->product('IMG-001');
        $this->assertMatchesRegularExpression('#^/api/backend/images/products/[0-9a-f-]{36}\.png$#', $saved->image);
        $this->assertMatchesRegularExpression('#^/api/backend/images/products/[0-9a-f-]{36}\.png$#', $saved->gallery[0]);
        Storage::disk('r2')->assertExists(substr($saved->image, strlen('/api/backend/images/')));
        Storage::disk('r2')->assertExists(substr($saved->gallery[0], strlen('/api/backend/images/')));
    }

    public function test_a_patch_workspace_product_commit_stores_inline_images_in_r2(): void
    {
        $this->actingAsUser('admin021');
        $snapshot = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $id = (string) Str::uuid();
        $image = 'data:image/png;base64,'.base64_encode(base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg=='
        ));

        $response = $this->postJson('/api/v1/frontend/workspace', [
            'id' => (string) Str::uuid(),
            'revision' => $snapshot['revision'],
            'partial' => true,
            'patch' => true,
            'ops' => ['choronai-next-catalog-v1' => ['rows' => ['upsert' => [[
                'id' => $id, 'sku' => 'IMG-002', 'name' => 'Photo patch product', 'type' => 'standard',
                'category' => 'fish', 'unit' => 'kg', 'price' => 1000, 'cost' => 0,
                'alertQuantity' => 0, 'image' => $image, 'gallery' => [$image],
                'stockByLocation' => [],
            ]], 'remove' => []]]],
        ])->assertOk();

        $saved = $this->product('IMG-002');
        $this->assertMatchesRegularExpression('#^/api/backend/images/products/[0-9a-f-]{36}\.png$#', $saved->image);
        $this->assertMatchesRegularExpression('#^/api/backend/images/products/[0-9a-f-]{36}\.png$#', $saved->gallery[0]);
        $row = collect($response->json('data.choronai-next-catalog-v1'))->firstWhere('id', $id);
        $this->assertNotNull($row);
        $this->assertSame($saved->image, $row['image'] ?? null);
        Storage::disk('r2')->assertExists(substr($saved->image, strlen('/api/backend/images/')));
        Storage::disk('r2')->assertExists(substr($saved->gallery[0], strlen('/api/backend/images/')));
    }

    public function test_a_retried_inline_product_commit_reuses_its_stored_photo(): void
    {
        $this->actingAsUser('admin021');
        $snapshot = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $image = 'data:image/png;base64,'.base64_encode(base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg=='
        ));
        $payload = [
            'id' => (string) Str::uuid(),
            'revision' => $snapshot['revision'],
            'partial' => true,
            'patch' => true,
            'ops' => ['choronai-next-catalog-v1' => ['rows' => ['upsert' => [[
                'id' => (string) Str::uuid(), 'sku' => 'IMG-RETRY', 'name' => 'Retry product', 'type' => 'standard',
                'category' => 'fish', 'unit' => 'kg', 'price' => 1000, 'cost' => 0,
                'alertQuantity' => 0, 'image' => $image, 'gallery' => [],
                'stockByLocation' => [],
            ]], 'remove' => []]]],
        ];

        $this->postJson('/api/v1/frontend/workspace', $payload)->assertOk();
        $saved = $this->product('IMG-RETRY')->image;
        $files = Storage::disk('r2')->allFiles('products');
        $this->postJson('/api/v1/frontend/workspace', $payload)->assertOk();
        $this->assertSame($saved, $this->product('IMG-RETRY')->image);
        $this->assertSame($files, Storage::disk('r2')->allFiles('products'));
    }

    public function test_the_products_image_column_holds_offline_images(): void
    {
        $this->assertSame('text', \Illuminate\Support\Facades\Schema::getColumnType('products', 'image'));
    }

    public function test_image_delete_requires_the_folder_permission(): void
    {
        $this->actingAsUser('admin021');
        $path = $this->post('/api/v1/uploads/images', [
            'folder' => 'products',
            'image' => $this->png('p.png'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('path');

        $this->actingAsUser('cashier01');
        $this->deleteJson('/api/v1/uploads/images/'.$path)->assertForbidden();
        Storage::disk('r2')->assertExists($path);

        $own = $this->post('/api/v1/uploads/images', [
            'folder' => 'user-profile',
            'image' => $this->png('me.png'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('path');
        $this->deleteJson('/api/v1/uploads/images/'.$own)->assertForbidden();
        Storage::disk('r2')->assertExists($own);
    }
}
