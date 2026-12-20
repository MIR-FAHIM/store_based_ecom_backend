<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Admin POS checkouts may set the real courier charge and a discount;
 * customer checkouts keep the fixed zone charge whatever they send.
 */
class OrderCheckoutAdjustmentsTest extends TestCase
{
    private User $admin;
    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', config('database.default'));
        foreach ([
            '0001_01_01_000000_create_users_table.php',
            '2026_01_06_075339_create_shops_table.php',
            '2026_01_06_081912_create_products_table.php',
            '2026_01_06_113903_create_carts_table.php',
            '2026_01_06_113914_create_cart_items_table.php',
            '2026_01_06_113927_create_orders_table.php',
            '2026_01_06_113937_create_order_items_table.php',
            '2026_01_14_043751_create_api_tokens_table.php',
            '2026_06_29_174110_create_online_payments_table.php',
            '2026_06_30_000001_add_payment_group_fields_to_orders_and_online_payments.php',
        ] as $migration) {
            (require database_path('migrations/' . $migration))->up();
        }

        if (!Schema::hasColumn('cart_items', 'shop_id')) {
            Schema::table('cart_items', fn (Blueprint $table) => $table->unsignedBigInteger('shop_id')->nullable());
        }

        Schema::disableForeignKeyConstraints();
        Http::fake();

        $this->admin = User::factory()->create(['user_type' => 'admin']);
        $this->customer = User::factory()->create(['user_type' => 'customer']);
    }

    public function test_admin_can_set_courier_charge_and_discount(): void
    {
        $this->cartWith([[1, 3, 120]]); // one shop, 3 x 120 = 360

        $data = $this->checkout($this->admin, ['is_outside_dhaka' => 1, 'shipping_cost' => 200, 'discount' => 50])
            ->assertCreated()
            ->json('data');

        $this->assertEquals(360, $data['subtotal']);
        $this->assertEquals(200, $data['shipping_fee']);
        $this->assertEquals(50, $data['discount']);
        $this->assertEquals(510, $data['total_payable']);
        $this->assertDatabaseHas('orders', ['shipping_fee' => 200, 'discount' => 50, 'total' => 510]);
    }

    public function test_customer_cannot_change_charge_or_discount(): void
    {
        $this->cartWith([[1, 3, 120]]);

        $data = $this->checkout($this->customer, ['is_outside_dhaka' => 1, 'shipping_cost' => 0, 'discount' => 300])
            ->assertCreated()
            ->json('data');

        $this->assertEquals(120, $data['shipping_fee']);
        $this->assertEquals(0, $data['discount']);
        $this->assertEquals(480, $data['total_payable']);
    }

    public function test_without_overrides_the_zone_charge_still_applies(): void
    {
        $this->cartWith([[1, 1, 100]]);

        $data = $this->checkout($this->admin, ['is_outside_dhaka' => 0])->assertCreated()->json('data');

        $this->assertEquals(60, $data['shipping_fee']);
        $this->assertEquals(160, $data['total_payable']);
    }

    public function test_discount_splits_across_shops_and_never_goes_below_zero(): void
    {
        // Shop 1: 300, shop 2: 100. Charge 100 is split 50/50, so gross is 350 and 150.
        $this->cartWith([[1, 1, 300], [2, 1, 100]]);

        $data = $this->checkout($this->admin, ['shipping_cost' => 100, 'discount' => 100])->assertCreated()->json('data');

        $this->assertEquals(100, $data['discount']);
        $this->assertEquals(400, $data['total_payable']);
        $discounts = collect($data['orders'])->pluck('discount')->map(fn ($d) => (float) $d)->sort()->values()->all();
        $this->assertEquals([30.0, 70.0], $discounts);

        // A discount bigger than the order is capped at the order amount.
        $this->cartWith([[1, 1, 50]]);
        $data = $this->checkout($this->admin, ['shipping_cost' => 0, 'discount' => 999])->assertCreated()->json('data');
        $this->assertEquals(50, $data['discount']);
        $this->assertEquals(0, $data['total_payable']);
    }

    public function test_negative_amounts_are_rejected(): void
    {
        $this->cartWith([[1, 1, 100]]);

        $this->checkout($this->admin, ['shipping_cost' => -10])->assertStatus(422);
        $this->checkout($this->admin, ['discount' => -5])->assertStatus(422);
    }

    /** @param array<int, array{0:int,1:int,2:float}> $lines [shopId, qty, unitPrice] */
    private function cartWith(array $lines): void
    {
        $cartId = DB::table('carts')->insertGetId([
            'user_id' => $this->customer->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($lines as [$shopId, $qty, $price]) {
            if (!DB::table('shops')->where('id', $shopId)->exists()) {
                DB::table('shops')->insert(['id' => $shopId, 'user_id' => $this->admin->id, 'name' => "Shop {$shopId}", 'status' => 'active']);
            }
            $productId = DB::table('products')->insertGetId([
                'name' => 'Product ' . Str::random(4),
                'slug' => Str::random(10),
                'user_id' => $this->admin->id,
                'category_id' => 1,
                'shop_id' => $shopId,
                'unit_price' => $price,
            ]);
            DB::table('cart_items')->insert([
                'cart_id' => $cartId,
                'product_id' => $productId,
                'shop_id' => $shopId,
                'qty' => $qty,
                'unit_price' => $price,
                'line_total' => $qty * $price,
            ]);
        }
    }

    private function checkout(User $actor, array $extra)
    {
        return $this->withToken($this->token($actor))->postJson('/api/orders/checkout', array_merge([
            'user_id' => $this->customer->id,
            'customer_name' => 'Test Customer',
            'customer_phone' => '01700000000',
            'shipping_address' => 'House 1, Dhaka',
            'payment_method' => 'cod',
            'platform' => 'web',
        ], $extra));
    }

    private function token(User $user): string
    {
        $token = 'checkout-test-' . $user->id;
        ApiToken::firstOrCreate(['token_hash' => hash('sha256', $token)], ['user_id' => $user->id, 'name' => 'Checkout Test']);

        return $token;
    }
}
