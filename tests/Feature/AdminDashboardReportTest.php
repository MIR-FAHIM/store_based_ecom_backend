<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminDashboardReportTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', config('database.default'));
        foreach ([
            '0001_01_01_000000_create_users_table.php',
            '2026_01_06_075339_create_shops_table.php',
            '2026_01_06_113927_create_orders_table.php',
            '2026_01_06_113937_create_order_items_table.php',
            '2026_01_14_043751_create_api_tokens_table.php',
            '2026_06_29_174110_create_online_payments_table.php',
            '2026_06_30_000001_add_payment_group_fields_to_orders_and_online_payments.php',
            '2026_08_16_000001_create_subscription_packages_table.php',
            '2026_08_16_000002_create_store_subscriptions_table.php',
            '2026_09_22_105000_add_payment_method_and_order_type_to_orders_table.php',
        ] as $migration) {
            (require database_path('migrations/' . $migration))->up();
        }

        // The production migration for these columns uses MySQL ALTER TABLE syntax.
        Schema::table('online_payments', function (Blueprint $table) {
            $table->unsignedBigInteger('order_id')->nullable()->change();
            $table->string('payment_type')->default('order');
            $table->unsignedBigInteger('store_id')->nullable();
            $table->unsignedBigInteger('store_subscription_id')->nullable();
        });

        // order_items references products, which these reports never read.
        Schema::disableForeignKeyConstraints();

        // Wednesday, so "this week" and "this month" both hold a few days.
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00'));

        $this->admin = User::factory()->create(['user_type' => 'admin']);
        $this->seedData();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_non_admin_cannot_read_reports(): void
    {
        $seller = User::factory()->create(['user_type' => 'seller']);

        foreach (['orders', 'shops', 'customers', 'subscriptions', 'top-shops'] as $section) {
            $this->withToken($this->token($seller))->getJson("/api/reports/admin/{$section}")->assertForbidden();
        }
    }

    public function test_order_report_separates_void_and_paid_amounts(): void
    {
        $response = $this->withToken($this->token($this->admin))->getJson('/api/reports/admin/orders?group=day')->assertOk();

        $totals = $response->json('data.totals');
        $this->assertSame(4, $totals['orders_count']);
        $this->assertSame(3, $totals['valid_orders_count']);
        $this->assertSame(1, $totals['void_orders_count']);
        $this->assertEquals(1900, $totals['gross_amount']);   // 1000 + 500 + 300 + 100 (cancelled)
        $this->assertEquals(1800, $totals['net_amount']);
        $this->assertEquals(1000, $totals['paid_amount']);
        $this->assertEquals(800, $totals['unpaid_amount']);
        $this->assertEquals(600, $totals['average_order_value']);

        $periods = $response->json('data.periods');
        $this->assertSame(2, $periods['today']['count']);      // includes the cancelled one
        $this->assertEquals(1000, $periods['today']['amount']); // cancelled excluded
        $this->assertSame(1, $periods['yesterday']['count']);
        $this->assertSame(1, $periods['last_month']['count']);

        $trend = $response->json('data.trend');
        $this->assertCount(30, $trend);
        $this->assertSame('2026-12-09', end($trend)['key']);
        $this->assertEquals(1000, end($trend)['amount']);

        $statuses = collect($response->json('data.by_status'))->pluck('count', 'value');
        $this->assertSame(1, $statuses['cancelled']);

        // Payment breakdowns add up to the net amount, not the gross.
        $this->assertEquals(1800, collect($response->json('data.by_payment_status'))->sum('amount'));
    }

    public function test_trend_groups_by_week_and_month(): void
    {
        $weeks = $this->withToken($this->token($this->admin))->getJson('/api/reports/admin/orders?group=week')->json('data.trend');
        $this->assertCount(12, $weeks);
        $this->assertSame('2026-12-07', end($weeks)['key']); // Monday of the current week
        $this->assertSame(3, end($weeks)['count']);         // today x2 + yesterday

        $months = $this->withToken($this->token($this->admin))->getJson('/api/reports/admin/shops?group=month')->json('data.trend');
        $this->assertCount(12, $months);
        $this->assertSame('2026-12', end($months)['key']);
        $this->assertSame(1, end($months)['count']);
        $this->assertSame(1, $months[10]['count']); // November
    }

    public function test_shop_and_customer_reports(): void
    {
        $shops = $this->withToken($this->token($this->admin))->getJson('/api/reports/admin/shops')->assertOk()->json('data');
        $this->assertSame(2, $shops['totals']['shops_count']);
        $this->assertSame(1, $shops['totals']['active_count']);
        $this->assertSame(1, $shops['totals']['with_active_subscription']);
        $this->assertSame(1, $shops['periods']['this_month']['count']);

        $customers = $this->withToken($this->token($this->admin))->getJson('/api/reports/admin/customers')->assertOk()->json('data');
        $this->assertSame(3, $customers['totals']['customers_count']);
        $this->assertSame(1, $customers['totals']['customers_with_orders']);
        $this->assertSame(1, $customers['periods']['today']['count']);
        $this->assertSame(2, $customers['periods']['this_week']['count']);
    }

    public function test_subscription_report_counts_gateway_and_manual_income(): void
    {
        $data = $this->withToken($this->token($this->admin))->getJson('/api/reports/admin/subscriptions')->assertOk()->json('data');

        $this->assertSame(3, $data['totals']['subscriptions_count']);
        $this->assertSame(2, $data['totals']['active_count']);
        $this->assertEquals(1500, $data['income']['gateway_income']); // the failed 1500 attempt is excluded
        $this->assertEquals(700, $data['income']['manual_income']);
        $this->assertEquals(2200, $data['income']['total_income']);
        $this->assertEquals(1500, $data['income']['periods']['today']['gateway']);
        $this->assertSame(2, $data['payment_attempts']['total']);
        $this->assertSame(1, $data['payment_attempts']['failed']);
        $this->assertEquals(50, $data['payment_attempts']['success_rate']);
        $this->assertEquals(1500, end($data['trend'])['gateway_income']);
    }

    public function test_top_shops_rank_by_revenue_without_cancelled_orders(): void
    {
        $shops = $this->withToken($this->token($this->admin))->getJson('/api/reports/admin/top-shops')->assertOk()->json('data.shops');

        $this->assertSame('Beta Shop', $shops[0]['name']);
        $this->assertEquals(1300, $shops[0]['revenue']);
        $this->assertSame(2, $shops[0]['orders_count']);
        $this->assertSame('Pro', $shops[0]['package']);
        $this->assertSame('Alpha Shop', $shops[1]['name']);
        $this->assertEquals(500, $shops[1]['revenue']); // the cancelled 100 order is not counted

        $today = $this->withToken($this->token($this->admin))->getJson('/api/reports/admin/top-shops?period=today')->json('data.shops');
        $this->assertCount(1, $today);
        $this->assertEquals(1000, $today[0]['revenue']);
    }

    private function seedData(): void
    {
        $now = Carbon::now();
        $owner = User::factory()->create(['user_type' => 'seller', 'created_at' => $now->copy()->subMonths(2)]);
        $buyer = User::factory()->create(['user_type' => 'customer', 'created_at' => $now->copy()->subMonths(2)]);
        User::factory()->create(['user_type' => 'customer', 'created_at' => $now->copy()->subDay()]);
        User::factory()->create(['user_type' => 'customer', 'created_at' => $now->copy()]);

        $alpha = DB::table('shops')->insertGetId(['user_id' => $owner->id, 'name' => 'Alpha Shop', 'status' => 'active', 'created_at' => $now->copy()->subMonth(), 'updated_at' => $now]);
        $beta = DB::table('shops')->insertGetId(['user_id' => $owner->id, 'name' => 'Beta Shop', 'status' => 'pending', 'created_at' => $now->copy()->subDays(2), 'updated_at' => $now]);

        $orders = [
            // [shop, total, status, payment_status, created_at]
            [$beta, 1000, 'delivered', 'paid', $now->copy()->subHour()],
            [$alpha, 100, 'cancelled', 'unpaid', $now->copy()->subHours(2)],
            [$alpha, 500, 'pending', 'unpaid', $now->copy()->subDay()],
            [$beta, 300, 'confirmed', 'unpaid', $now->copy()->subMonth()],
        ];
        foreach ($orders as $i => [$shop, $total, $status, $paymentStatus, $at]) {
            $orderId = DB::table('orders')->insertGetId([
                'user_id' => $buyer->id, 'order_number' => 'ORD-' . $i, 'status' => $status, 'payment_status' => $paymentStatus,
                'total' => $total, 'subtotal' => $total, 'created_at' => $at, 'updated_at' => $at,
            ]);
            DB::table('order_items')->insert(['order_id' => $orderId, 'shop_id' => $shop, 'qty' => 1, 'unit_price' => $total, 'line_total' => $total, 'created_at' => $at, 'updated_at' => $at]);
        }

        $pro = DB::table('subscription_packages')->insertGetId(['name' => 'Pro', 'slug' => 'pro', 'price' => 1500, 'created_at' => $now, 'updated_at' => $now]);
        $basic = DB::table('subscription_packages')->insertGetId(['name' => 'Basic', 'slug' => 'basic', 'price' => 700, 'created_at' => $now, 'updated_at' => $now]);

        $gatewaySub = DB::table('store_subscriptions')->insertGetId(['store_id' => $beta, 'subscription_package_id' => $pro, 'status' => 'active', 'price' => 1500, 'payment_status' => 'paid', 'payment_reference' => 'SSL-1', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('store_subscriptions')->insert(['store_id' => $alpha, 'subscription_package_id' => $basic, 'status' => 'expired', 'price' => 700, 'payment_status' => 'paid', 'payment_reference' => 'ADMIN_ASSIGNED_CASH', 'created_at' => $now->copy()->subMonth(), 'updated_at' => $now]);
        DB::table('store_subscriptions')->insert(['store_id' => $beta, 'subscription_package_id' => $pro, 'status' => 'active', 'price' => 1500, 'payment_status' => 'paid', 'payment_reference' => 'SSL-1', 'created_at' => $now->copy()->subDays(3), 'updated_at' => $now]);

        DB::table('online_payments')->insert([
            ['payment_type' => 'store_subscription', 'store_subscription_id' => $gatewaySub, 'gateway' => 'sslcommerz', 'merchant_transaction_id' => 'T1', 'amount' => 1500, 'status' => 'success', 'paid_at' => $now, 'created_at' => $now, 'updated_at' => $now],
            ['payment_type' => 'store_subscription', 'store_subscription_id' => $gatewaySub, 'gateway' => 'sslcommerz', 'merchant_transaction_id' => 'T2', 'amount' => 1500, 'status' => 'failed', 'paid_at' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    private function token(User $user): string
    {
        $token = 'dash-test-' . $user->id;
        ApiToken::firstOrCreate(['token_hash' => hash('sha256', $token)], ['user_id' => $user->id, 'name' => 'Dashboard Test']);

        return $token;
    }
}
