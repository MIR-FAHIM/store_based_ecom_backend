<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Category;
use App\Models\Shops;
use App\Models\StoreCategory;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductUploadAndShopPhotoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        foreach ([
            '0001_01_01_000000_create_users_table.php',
            '2026_01_06_075339_create_shops_table.php',
            '2026_01_06_081812_create_categories_table.php',
            '2026_01_06_081912_create_products_table.php',
            '2026_01_06_083152_create_product_images_table.php',
            '2026_01_14_043751_create_api_tokens_table.php',
            '2026_01_18_093744_create_uploads_table.php',
            '2026_06_24_152450_create_product_create_error_logs_table.php',
            '2026_08_19_000005_create_store_categories_table.php',
            '2026_08_23_000001_create_store_products_table.php',
            '2026_08_23_000003_add_seller_id_to_uploads_table.php',
            '2026_09_01_000001_add_code_to_shops_table.php',
            '2026_09_08_000001_add_product_limit_to_shops_table.php',
            '2026_09_28_000002_add_must_buy_package_to_users_table.php',
        ] as $migration) {
            (require database_path('migrations/' . $migration))->up();
        }
    }

    public function test_seller_can_create_product_with_weight_typed_as_text_and_bangla_digits(): void
    {
        $seller = User::factory()->create(['user_type' => 'seller']);
        $shop = Shops::create(['user_id' => $seller->id, 'slug' => 'gur-shop', 'status' => 'active']);
        $category = Category::create(['name' => 'Ready Food', 'slug' => 'ready-food']);
        StoreCategory::create(['store_id' => $shop->id, 'category_id' => $category->id, 'is_active' => true]);

        $response = $this->withToken($this->tokenFor($seller))->postJson('/api/products/create', [
            'name' => 'খাটি ঝোল গুড়',
            'added_by' => (string) $seller->id,
            'user_id' => $seller->id,
            'shop_id' => $shop->id,
            'category_id' => $category->id,
            'unit_price' => '৪০০',
            'purchase_price' => '360 tk',
            'current_stock' => '10',
            'unit' => 'kg',
            'weight' => '10 Kg',
            'stock_visibility_state' => '1',
        ]);

        $response->assertCreated();
        $this->assertDatabaseHas('products', [
            'shop_id' => $shop->id,
            'unit_price' => 400,
            'purchase_price' => 360,
            'weight' => 10,
            'added_by' => 'seller',
            'stock_visibility_state' => 'quantity',
        ]);
        $this->assertDatabaseHas('store_products', ['store_id' => $shop->id, 'stock' => 10]);
    }

    public function test_weight_without_any_number_is_still_rejected(): void
    {
        $seller = User::factory()->create(['user_type' => 'seller']);
        $shop = Shops::create(['user_id' => $seller->id, 'slug' => 'w-shop', 'status' => 'active']);
        $category = Category::create(['name' => 'Food', 'slug' => 'food']);
        StoreCategory::create(['store_id' => $shop->id, 'category_id' => $category->id, 'is_active' => true]);

        $this->withToken($this->tokenFor($seller))->postJson('/api/products/create', [
            'name' => 'Item',
            'user_id' => $seller->id,
            'shop_id' => $shop->id,
            'category_id' => $category->id,
            'unit_price' => '100',
            'weight' => 'heavy',
        ])->assertUnprocessable()->assertJsonStructure(['errors' => ['weight']]);
    }

    public function test_owner_can_upload_profile_picture_and_cover_photo(): void
    {
        Storage::fake('public');
        $seller = User::factory()->create(['user_type' => 'seller']);
        $shop = Shops::create(['user_id' => $seller->id, 'slug' => 'photo-shop', 'status' => 'active']);

        $response = $this->withToken($this->tokenFor($seller))->post("/api/seller/stores/{$shop->id}/branding", [
            'logo' => UploadedFile::fake()->image('logo.png', 400, 400),
            'banner' => UploadedFile::fake()->image('cover.png', 1600, 900),
        ], ['Accept' => 'application/json']);

        $response->assertOk()->assertJsonPath('status', 'success');
        $shop->refresh();
        $this->assertNotNull($shop->logo);
        $this->assertNotNull($shop->banner);
        $this->assertNotNull($response->json('data.logo.url'));
        $this->assertNotNull($response->json('data.banner.url'));
        Storage::disk('public')->assertExists("shops/{$shop->id}");
    }

    public function test_other_seller_cannot_change_someone_elses_shop_photos(): void
    {
        Storage::fake('public');
        $owner = User::factory()->create(['user_type' => 'seller']);
        $other = User::factory()->create(['user_type' => 'seller']);
        $shop = Shops::create(['user_id' => $owner->id, 'slug' => 'not-yours', 'status' => 'active']);

        $this->withToken($this->tokenFor($other))->post("/api/seller/stores/{$shop->id}/branding", [
            'logo' => UploadedFile::fake()->image('logo.png'),
        ], ['Accept' => 'application/json'])->assertNotFound();

        $this->assertNull($shop->fresh()->logo);
    }

    public function test_non_image_is_rejected(): void
    {
        Storage::fake('public');
        $seller = User::factory()->create(['user_type' => 'seller']);
        $shop = Shops::create(['user_id' => $seller->id, 'slug' => 'pdf-shop', 'status' => 'active']);

        $this->withToken($this->tokenFor($seller))->post("/api/seller/stores/{$shop->id}/branding", [
            'banner' => UploadedFile::fake()->create('file.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertUnprocessable();
    }

    private function tokenFor(User $user): string
    {
        $token = "product-photo-test-{$user->id}";
        ApiToken::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
            'name' => 'Product and photo test',
        ]);

        return $token;
    }
}
