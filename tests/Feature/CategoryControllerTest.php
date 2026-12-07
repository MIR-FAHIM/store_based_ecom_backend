<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CategoryControllerTest extends TestCase
{
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', config('database.default'));
        foreach ([
            '0001_01_01_000000_create_users_table.php',
            '2026_01_06_081812_create_categories_table.php',
            '2026_01_14_043751_create_api_tokens_table.php',
            '2026_01_18_093744_create_uploads_table.php',
        ] as $migration) {
            (require database_path('migrations/' . $migration))->up();
        }

        $admin = User::factory()->create(['user_type' => 'admin']);
        $this->token = 'category-test-' . $admin->id;
        ApiToken::create(['user_id' => $admin->id, 'token_hash' => hash('sha256', $this->token), 'name' => 'Category Test']);
    }

    /** Regression: creating without a banner failed with "Undefined property: Category::$banner". */
    public function test_create_category_without_any_images(): void
    {
        $response = $this->withToken($this->token)->postJson('/api/categories/create', [
            'name' => 'Pet Food',
        ]);

        $response->assertCreated()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.name', 'Pet Food')
            ->assertJsonPath('data.slug', 'pet-food')
            ->assertJsonPath('data.banner', null)
            ->assertJsonPath('data.is_active', 1)
            ->assertJsonPath('data.level', 0);

        $this->assertDatabaseHas('categories', ['name' => 'Pet Food', 'banner' => null]);
    }

    /** The exact payload the admin "All categories" page sends when no image is picked. */
    public function test_create_category_with_admin_page_payload_and_no_banner(): void
    {
        $this->withToken($this->token)->postJson('/api/categories/create', [
            'name' => 'Pet Toys',
            'parent_id' => 0,
            'order_level' => 0,
            'is_active' => 1,
            'commision_rate' => 0,
            'featured' => 0,
            'top' => 0,
            'digital' => 0,
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Pet Toys')
            ->assertJsonPath('data.banner', null)
            ->assertJsonPath('data.icon_image', null);
    }

    public function test_create_category_with_upload_ids_returns_the_images(): void
    {
        $now = now();
        [$banner, $icon, $cover] = collect(['banner.jpg', 'icon.svg', 'cover.jpg'])
            ->map(fn ($file) => DB::table('uploads')->insertGetId(['file_name' => 'uploads/' . $file, 'file_original_name' => $file, 'created_at' => $now, 'updated_at' => $now]))
            ->all();

        $response = $this->withToken($this->token)->postJson('/api/categories/create', [
            'parent_id' => 0,
            'name' => 'Electronics',
            'order_level' => 5,
            'is_active' => 1,
            'commision_rate' => 12.5,
            'banner' => $banner,
            'icon' => $icon,
            'cover_image' => $cover,
            'featured' => 1,
            'meta_title' => 'Electronics',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.name', 'Electronics')
            ->assertJsonPath('data.order_level', 5)
            ->assertJsonPath('data.commision_rate', 12.5)
            ->assertJsonPath('data.banner.id', $banner)
            ->assertJsonPath('data.banner.file_name', 'uploads/banner.jpg')
            ->assertJsonPath('data.icon_image.id', $icon)
            ->assertJsonPath('data.cover_image.id', $cover)
            ->assertJsonPath('data.meta_title', 'Electronics');
    }

    public function test_create_sub_category_without_images(): void
    {
        $parent = $this->withToken($this->token)->postJson('/api/categories/create', ['name' => 'Pets'])->assertCreated()->json('data.id');

        $this->withToken($this->token)->postJson('/api/categories/create', ['name' => 'Cats', 'parent_id' => $parent])
            ->assertCreated()
            ->assertJsonPath('data.parent_id', $parent)
            ->assertJsonPath('data.level', 1)
            ->assertJsonPath('data.parent.name', 'Pets');
    }
}
