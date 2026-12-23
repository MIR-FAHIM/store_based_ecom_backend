<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\CatalogProduct;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Shops;
use App\Models\StoreCategory;
use App\Models\StoreProduct;
use App\Models\Upload;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReadyCatalogTest extends TestCase
{
    private User $admin;
    private User $seller;
    private Shops $source;
    private Shops $shop;
    private Category $category;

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
            '2026_08_19_000005_create_store_categories_table.php',
            '2026_08_23_000001_create_store_products_table.php',
            '2026_08_23_000003_add_seller_id_to_uploads_table.php',
            '2026_09_01_000001_add_code_to_shops_table.php',
            '2026_09_08_000001_add_product_limit_to_shops_table.php',
            '2026_09_28_000002_add_must_buy_package_to_users_table.php',
            '2026_12_23_000001_create_ready_catalog_tables.php',
        ] as $migration) {
            (require database_path('migrations/' . $migration))->up();
        }
        (require glob(database_path('migrations/*_create_brands_table.php'))[0])->up();

        Storage::fake('public');
        $this->admin = User::factory()->create(['user_type' => 'admin']);
        $sourceOwner = User::factory()->create(['user_type' => 'seller']);
        $this->seller = User::factory()->create(['user_type' => 'seller']);
        $this->source = Shops::create(['user_id' => $sourceOwner->id, 'slug' => 'source', 'status' => 'active']);
        $this->shop = Shops::create(['user_id' => $this->seller->id, 'slug' => 'new-shop', 'status' => 'active']);
        $this->category = Category::create(['name' => 'Rice', 'slug' => 'rice']);
    }

    public function test_admin_adds_product_and_shop_gets_its_own_copy(): void
    {
        $original = $this->product('Miniket Rice', 75);
        $item = $this->catalogItem($original);

        $this->as($this->seller)->getJson("/api/seller/stores/{$this->shop->id}/product-catalog?search=miniket")
            ->assertOk()
            ->assertJsonPath('data.data.0.suggested_price', 75)
            ->assertJsonPath('data.data.0.already_added_to_store', false);

        $this->pick([['catalog_product_id' => $item->id, 'price' => 80, 'stock' => 12]])
            ->assertCreated()->assertJsonPath('data.added.0.price', 80);

        $copy = Product::where('shop_id', $this->shop->id)->firstOrFail();
        $this->assertSame($this->seller->id, (int) $copy->user_id);
        $this->assertSame(12, $copy->current_stock);
        $this->assertDatabaseHas('store_products', ['store_id' => $this->shop->id, 'product_id' => $copy->id, 'is_active' => 1]);
        $this->assertDatabaseHas('store_categories', ['store_id' => $this->shop->id, 'category_id' => $this->category->id, 'is_active' => 1]);
        $this->assertSame(1, $copy->images()->count());

        $this->as($this->seller)->postJson("/api/products/update/{$copy->id}", ['unit_price' => 90])->assertOk();
        $this->assertEquals(75, $original->fresh()->unit_price);
        $this->assertEquals(90, $copy->fresh()->unit_price);

        // Both apps list a shop's products through this endpoint.
        $this->as($this->seller)->getJson("/api/shops/products/{$this->shop->id}")->assertOk()->assertJsonPath('data.total', 1);
        $this->as($this->seller)->getJson("/api/seller/stores/{$this->shop->id}/product-catalog")
            ->assertJsonPath('data.data.0.already_added_to_store', true);
    }

    public function test_same_item_is_not_added_twice_but_can_return_after_delete(): void
    {
        $item = $this->catalogItem($this->product('Egg', 12));
        $payload = [['catalog_product_id' => $item->id, 'price' => 12]];

        $this->pick($payload)->assertCreated();
        $this->pick($payload)->assertOk()->assertJsonPath('data.skipped.0.reason', 'already_added');
        $this->assertSame(1, Product::where('shop_id', $this->shop->id)->count());

        Product::where('shop_id', $this->shop->id)->delete();
        $this->pick($payload)->assertCreated();
        $this->assertDatabaseCount('catalog_picks', 1);
    }

    public function test_price_must_be_confirmed(): void
    {
        $item = $this->catalogItem($this->product('Milk', 95));

        $this->pick([['catalog_product_id' => $item->id]])->assertUnprocessable();
        $this->pick([['catalog_product_id' => $item->id, 'price' => 0]])->assertUnprocessable();
        $this->assertSame(0, Product::where('shop_id', $this->shop->id)->count());
    }

    public function test_package_limit_stops_the_whole_pick(): void
    {
        $this->shop->update(['product_limit' => 1]);
        $items = collect(['A', 'B'])->map(fn ($name) => ['catalog_product_id' => $this->catalogItem($this->product($name, 5))->id, 'price' => 5])->all();

        $this->pick($items)->assertUnprocessable();
        $this->assertSame(0, Product::where('shop_id', $this->shop->id)->count());
        $this->pick([$items[0]])->assertCreated()->assertJsonPath('data.remaining_product_limit', 0);
        $this->as($this->seller)->getJson("/api/seller/stores/{$this->shop->id}/product-catalog/info")
            ->assertOk()->assertJsonPath('data.remaining_product_limit', 0)->assertJsonPath('data.categories.0.total', 2);
    }

    public function test_pick_does_not_hide_existing_products_of_a_shop_without_categories(): void
    {
        $other = Category::create(['name' => 'Soap', 'slug' => 'soap']);
        $own = $this->product('My soap', 30, $this->shop, $other);
        StoreProduct::create(['store_id' => $this->shop->id, 'product_id' => $own->id, 'is_active' => true]);

        $this->pick([['catalog_product_id' => $this->catalogItem($this->product('Rice', 60))->id, 'price' => 60]])->assertCreated();

        $this->assertEqualsCanonicalizing(
            [$other->id, $this->category->id],
            StoreCategory::where('store_id', $this->shop->id)->where('is_active', true)->pluck('category_id')->all()
        );
    }

    public function test_hidden_items_and_other_shops_are_refused(): void
    {
        $item = $this->catalogItem($this->product('Oil', 180));
        $payload = ['items' => [['catalog_product_id' => $item->id, 'price' => 180]]];

        $this->as($this->seller)->postJson("/api/seller/stores/{$this->source->id}/products/add-from-catalog", $payload)->assertNotFound();
        $this->as($this->admin)->putJson("/api/admin/catalog/{$item->id}", ['status' => 'hidden'])->assertOk();
        $this->pick($payload['items'])->assertOk()->assertJsonPath('data.skipped.0.reason', 'not_available');
    }

    public function test_only_admin_manages_catalog_and_products_without_image_are_left_out(): void
    {
        $product = $this->product('No image', 10);
        ProductImage::where('product_id', $product->id)->delete();
        $product->update(['thumbnail_img' => null]);

        $this->as($this->seller)->postJson('/api/admin/catalog/from-products', ['product_ids' => [$product->id]])->assertForbidden();
        $this->as($this->seller)->getJson('/api/admin/catalog')->assertForbidden();
        $this->as($this->admin)->postJson('/api/admin/catalog/from-products', ['product_ids' => [$product->id]])
            ->assertOk()->assertJsonPath('data.no_image.0', $product->id);
        $this->assertDatabaseCount('catalog_products', 0);
    }

    public function test_catalog_image_survives_the_original_and_cannot_be_deleted(): void
    {
        $product = $this->product('Apple', 280);
        $item = $this->catalogItem($product);
        $image = $item->images()->first()->upload;
        Storage::disk('public')->delete(Upload::find($product->thumbnail_img)->file_name);

        Storage::disk('public')->assertExists($image->file_name);
        $this->as($this->admin)->deleteJson("/api/uploads/{$image->id}")->assertUnprocessable();
        Storage::disk('public')->assertExists($image->file_name);
    }

    public function test_other_seller_cannot_change_or_delete_a_product(): void
    {
        $product = $this->product('Not yours', 50);
        $image = $product->images()->first();

        $this->as($this->seller);
        $this->postJson("/api/products/update/{$product->id}", ['unit_price' => 1])->assertForbidden();
        $this->deleteJson("/api/products/delete/{$product->id}")->assertForbidden();
        $this->deleteJson("/api/products/images/delete/{$image->id}")->assertForbidden();
        $this->postJson("/api/products/images/add/{$product->id}", ['image' => '1'])->assertForbidden();
        $this->postJson("/api/products/images/upload/{$product->id}", ['images' => [['upload_id' => 1]]])->assertForbidden();
        $this->assertEquals(50, $product->fresh()->unit_price);

        $this->as($this->admin)->postJson("/api/products/update/{$product->id}", ['unit_price' => 55])->assertOk();
        $this->as($this->source->user)->deleteJson("/api/products/delete/{$product->id}")->assertOk();
    }

    private function pick(array $items)
    {
        return $this->as($this->seller)->postJson("/api/seller/stores/{$this->shop->id}/products/add-from-catalog", ['items' => $items]);
    }

    private function product(string $name, float $price, ?Shops $shop = null, ?Category $category = null): Product
    {
        $shop ??= $this->source;
        $path = 'products/' . uniqid() . '.jpg';
        Storage::disk('public')->put($path, 'image');
        $upload = Upload::create(['file_original_name' => 'a.jpg', 'file_name' => $path, 'extension' => 'jpg', 'type' => 'image/jpeg']);
        $product = Product::create([
            'name' => $name,
            'user_id' => $shop->user_id,
            'shop_id' => $shop->id,
            'category_id' => ($category ?? $this->category)->id,
            'unit_price' => $price,
            'thumbnail_img' => $upload->id,
            'slug' => uniqid(),
        ]);
        ProductImage::create(['product_id' => $product->id, 'image' => $upload->id, 'is_primary' => true]);

        return $product;
    }

    private function catalogItem(Product $product): CatalogProduct
    {
        $this->as($this->admin)->postJson('/api/admin/catalog/from-products', ['product_ids' => [$product->id]])->assertCreated();

        return CatalogProduct::where('source_product_id', $product->id)->firstOrFail();
    }

    private function as(User $user): static
    {
        $token = "ready-catalog-test-{$user->id}";
        ApiToken::firstOrCreate(['token_hash' => hash('sha256', $token)], ['user_id' => $user->id, 'name' => 'Ready catalog test']);

        return $this->withToken($token);
    }
}
