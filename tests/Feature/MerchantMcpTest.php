<?php

namespace Tests\Feature;

use App\Models\CustomerPreferenceStore;
use App\Models\McpGrant;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shops;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class MerchantMcpTest extends TestCase
{
    private const CALLBACK = 'https://claude.ai/api/mcp/auth_callback';
    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    private User $seller;
    private Shops $shop;
    private Shops $otherShop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        foreach ([
            '0001_01_01_000000_create_users_table.php',
            '2026_01_06_075339_create_shops_table.php',
            '2026_01_06_081912_create_products_table.php',
            '2026_01_06_113927_create_orders_table.php',
            '2026_01_06_113937_create_order_items_table.php',
            '2026_01_14_043751_create_api_tokens_table.php',
            '2026_08_25_000001_create_customer_preferences_store_table.php',
            '2026_09_01_000001_add_code_to_shops_table.php',
            '2026_09_21_112724_create_customer_ledgers_table.php',
            '2026_09_21_112742_add_baki_fields_to_customer_preferences_and_orders_tables.php',
            '2026_09_22_103000_create_store_cash_logs_table.php',
            '2026_09_22_105000_add_payment_method_and_order_type_to_orders_table.php',
            '2026_12_23_000002_create_mcp_grants_table.php',
        ] as $migration) {
            (require database_path('migrations/' . $migration))->up();
        }

        $this->seller = User::factory()->create([
            'user_type' => 'seller', 'phone' => '01711111111', 'password' => Hash::make('secret-1'),
        ]);
        $other = User::factory()->create(['user_type' => 'seller', 'phone' => '01822222222']);
        $this->shop = Shops::create(['user_id' => $this->seller->id, 'name' => 'My shop', 'slug' => 'mine', 'status' => 'active']);
        $this->otherShop = Shops::create(['user_id' => $other->id, 'name' => 'Other shop', 'slug' => 'other', 'status' => 'active']);
    }

    public function test_claude_can_find_the_sign_in_and_connect(): void
    {
        $base = config('merchant_mcp.base_url');
        $metadata = "$base/.well-known/oauth-protected-resource";

        $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'])
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="' . $metadata . '", scope="merchant:read"');

        foreach (['', '/public/api/mcp'] as $path) {
            $this->getJson('/.well-known/oauth-protected-resource' . $path)->assertOk()
                ->assertJsonPath('resource', "$base/api/mcp")
                ->assertJsonPath('authorization_servers', [$base]);
        }
        foreach (['oauth-authorization-server/public', 'openid-configuration'] as $path) {
            $this->getJson('/.well-known/' . $path)->assertOk()
                ->assertJsonPath('issuer', $base)
                ->assertJsonPath('code_challenge_methods_supported', ['S256']);
        }

        $this->get('/api/mcp/authorize?' . http_build_query($this->authorizeParams()))
            ->assertOk()->assertSee('name="password"', false)->assertHeader('X-Frame-Options', 'DENY');

        $token = $this->connect()['access_token'];
        $this->rpc($token, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => []])
            ->assertOk()->assertJsonPath('result.protocolVersion', '2025-06-18');
        $this->rpc($token, 'initialize', ['protocolVersion' => '2099-01-01'])->assertJsonPath('result.protocolVersion', '2025-11-25');

        $tools = $this->rpc($token, 'tools/list')->assertOk()->json('result.tools');
        $this->assertCount(6, $tools);
        foreach ($tools as $tool) {
            $this->assertTrue($tool['annotations']['readOnlyHint']);
        }
    }

    public function test_protocol_edges(): void
    {
        $token = $this->connect()['access_token'];
        $headers = ['Authorization' => "Bearer $token"];

        $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $headers)
            ->assertStatus(202)->assertContent('');
        $this->get('/api/mcp', $headers)->assertStatus(405);
        $this->get('/api/mcp')->assertUnauthorized();
        $this->postJson('/api/mcp', [['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']], $headers)->assertStatus(400);
        $this->rpc($token, 'ping', [], ['MCP-Protocol-Version' => '1999-01-01'])->assertStatus(400);
        $this->rpc($token, 'ping', [], ['Origin' => 'https://evil.example'])->assertForbidden();
        $this->rpc($token, 'ping', [], ['Origin' => 'https://claude.ai', 'MCP-Protocol-Version' => '2025-11-25'])->assertOk();
        $this->rpc($token, 'nope')->assertJsonPath('error.code', -32601);
        $this->assertStringContainsString('"result":{}', $this->rpc($token, 'ping')->getContent());
        $this->assertStringContainsString('"properties":{}', $this->rpc($token, 'tools/list')->getContent());
    }

    public function test_only_claude_can_receive_a_code(): void
    {
        $this->postJson('/api/mcp/register', ['redirect_uris' => [self::CALLBACK]])->assertCreated()
            ->assertJsonPath('token_endpoint_auth_method', 'none')->assertJsonMissingPath('client_secret');
        $this->postJson('/api/mcp/register', ['redirect_uris' => ['http://localhost:3118/callback']])->assertCreated();

        foreach ([
            'https://evil.example/cb', self::CALLBACK . '.evil.example', self::CALLBACK . '?x=1',
            'http://localhost.evil.example:80/callback', 'http://localhost:80@evil.example/callback', 'javascript:alert(1)',
        ] as $uri) {
            $this->postJson('/api/mcp/register', ['redirect_uris' => [$uri]])->assertStatus(400);
            $this->post('/api/mcp/authorize', $this->authorizeParams(['redirect_uri' => $uri]) + $this->login())
                ->assertStatus(400)->assertHeaderMissing('Location');
        }

        $this->assertStringContainsString('error=invalid_request', $this->post('/api/mcp/authorize',
            $this->authorizeParams(['code_challenge' => '']) + $this->login())->headers->get('Location'));
        $this->assertStringContainsString('error=invalid_target', $this->post('/api/mcp/authorize',
            $this->authorizeParams(['resource' => 'https://other.example/mcp']) + $this->login())->headers->get('Location'));
        $this->assertStringContainsString('error=access_denied', $this->post('/api/mcp/authorize',
            $this->authorizeParams() + ['action' => 'cancel'])->headers->get('Location'));
        $this->assertSame(0, McpGrant::count());
    }

    public function test_only_active_merchants_can_sign_in(): void
    {
        $post = fn (array $login) => $this->post('/api/mcp/authorize', $this->authorizeParams() + $login);

        $post($this->login('secret-1', '+880 1711-111111'))->assertRedirect();
        $post($this->login('wrong-pass'))->assertStatus(401)->assertDontSee('wrong-pass');

        User::factory()->create(['user_type' => 'customer', 'phone' => '01933333333', 'password' => Hash::make('secret-1')]);
        $post($this->login('secret-1', '01933333333'))->assertStatus(401);

        $this->shop->update(['status' => 'suspended']);
        $post($this->login())->assertStatus(403);
        $this->shop->update(['status' => 'active']);
        $this->seller->update(['banned' => 1]);
        $post($this->login())->assertStatus(403);
        $this->seller->update(['banned' => 0]);

        // One wrong attempt was made above. Writing the number differently must not reset the count.
        foreach (['01711111111', '8801711111111', '+88 01711 111111', '01711-111111'] as $number) {
            $post($this->login('wrong-pass', $number))->assertStatus(401);
        }
        $post($this->login())->assertStatus(429);
        $post($this->login('secret-1', '+8801711111111'))->assertStatus(429);
    }

    public function test_codes_and_refresh_tokens_cannot_be_replayed(): void
    {
        $code = $this->code();
        $this->exchange($code, ['code_verifier' => str_repeat('a', 43)])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->exchange($code, ['redirect_uri' => 'https://claude.com/api/mcp/auth_callback'])->assertStatus(400);
        $first = $this->exchange($code)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();

        // The answer got lost: the same refresh token works again shortly after, but not later.
        $second = $this->refresh($first['refresh_token'])->assertOk()->json();
        $this->rpc($first['access_token'], 'ping')->assertUnauthorized();
        $this->rpc($second['access_token'], 'ping')->assertOk();
        $third = $this->refresh($first['refresh_token'])->assertOk()->json();

        $this->travel(2)->minutes();
        $this->refresh($first['refresh_token'])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->rpc($third['access_token'], 'ping')->assertUnauthorized();
        $this->refresh($third['refresh_token'])->assertStatus(400);

        $code = $this->code();
        $token = $this->exchange($code)->json('access_token');
        $this->exchange($code)->assertStatus(400);
        $this->rpc($token, 'ping')->assertUnauthorized();

        $code = $this->code();
        $this->travel(6)->minutes();
        $this->exchange($code)->assertStatus(400);
    }

    public function test_access_ends_when_it_should_and_never_opens_the_normal_api(): void
    {
        $tokens = $this->connect();
        $this->getJson('/api/auth/tokens', ['Authorization' => 'Bearer ' . $tokens['access_token']])->assertUnauthorized();

        $this->travel(61)->minutes();
        $this->rpc($tokens['access_token'], 'ping')->assertUnauthorized();
        $tokens = $this->refresh($tokens['refresh_token'])->assertOk()->json();

        $this->shop->update(['status' => 'banned']);
        $this->rpc($tokens['access_token'], 'ping')->assertUnauthorized();
        $this->shop->update(['status' => 'active']);
        $this->rpc($tokens['access_token'], 'ping')->assertOk();

        $this->seller->update(['password' => Hash::make('new-password')]);
        $this->rpc($tokens['access_token'], 'ping')->assertUnauthorized();
        $this->refresh($tokens['refresh_token'])->assertStatus(400);

        $row = json_encode(\DB::table('mcp_grants')->get());
        $this->assertStringNotContainsString($tokens['access_token'], $row);
        $this->assertStringNotContainsString($tokens['refresh_token'], $row);
    }

    public function test_tools_show_only_the_merchants_own_data(): void
    {
        $this->travelTo('2026-12-20 12:00:00');
        $this->order($this->shop, 'ORD-1', 'Completed', 100);
        $this->travelTo('2026-12-23 12:00:00');
        $this->order($this->shop, 'ORD-2', 'Pending', 250);
        $foreign = $this->order($this->otherShop, 'ORD-9', 'Pending', 999);
        $mixed = $this->order($this->shop, 'ORD-3', 'Pending', 70);
        $mixed->items()->create(['shop_id' => $this->otherShop->id, 'product_name' => 'Secret item', 'unit_price' => 500, 'qty' => 1, 'line_total' => 500]);
        $mixed->update(['total' => 570]);

        foreach ([[$this->shop, 'Rice', 3], [$this->shop, 'Oil', 0], [$this->shop, 'Salt', 90], [$this->otherShop, 'Hidden', 1]] as [$shop, $name, $stock]) {
            Product::forceCreate(['user_id' => $shop->user_id, 'shop_id' => $shop->id, 'name' => $name, 'added_by' => 'seller',
                'slug' => strtolower($name), 'unit_price' => 50, 'current_stock' => $stock, 'category_id' => 1]);
        }
        $customer = User::factory()->create(['name' => 'Karim', 'phone' => '01555555555']);
        CustomerPreferenceStore::create(['customer_user_id' => $customer->id, 'seller_id' => $this->seller->id, 'total_baki' => 320]);
        CustomerPreferenceStore::create(['customer_user_id' => $customer->id, 'seller_id' => $this->otherShop->user_id, 'total_baki' => 9000]);

        $token = $this->connect()['access_token'];

        $orders = $this->tool($token, 'list_orders');
        $this->assertSame(['ORD-3', 'ORD-2', 'ORD-1'], array_column($orders['orders'], 'order_number'));
        $this->assertEquals([70, 250, 100], array_column($orders['orders'], 'total'));
        $this->assertSame('2026-12-20 12:00', $orders['orders'][2]['ordered_at']);
        $this->assertSame(['ORD-1'], array_column($this->tool($token, 'list_orders', ['status' => 'completed'])['orders'], 'order_number'));
        $this->assertSame(2, $this->tool($token, 'list_orders', ['from' => '2026-12-23', 'to' => '2026-12-23'])['total_orders']);
        $this->assertSame(0, $this->tool($token, 'list_orders', ['search' => 'ORD-9'])['total_orders']);
        $this->assertCount(1, $this->tool($token, 'list_orders', ['limit' => 1, 'page' => 2])['orders']);

        $this->assertSame('01700000000', $this->tool($token, 'get_order', ['order_number' => '#ORD-2'])['customer_phone']);
        $this->assertStringNotContainsString('Secret item', json_encode($this->tool($token, 'get_order', ['order_number' => 'ORD-3'])));
        foreach (['ORD-9', (string) $foreign->id] as $number) {
            $this->assertFalse($this->tool($token, 'get_order', ['order_number' => $number])['found']);
        }

        $sales = $this->tool($token, 'sales_summary', ['period' => 'custom', 'from' => '2026-12-20', 'to' => '2026-12-20']);
        $this->assertSame(1, $sales['orders']);
        $this->assertEquals(320, $sales['summary']['total_store_outstanding_baki']);

        $this->assertSame(3, $this->tool($token, 'list_products')['total_products']);
        $this->assertSame(['Rice'], array_column($this->tool($token, 'list_products', ['stock' => 'low'])['products'], 'name'));
        $this->assertSame(['Oil'], array_column($this->tool($token, 'list_products', ['stock' => 'out'])['products'], 'name'));
        $this->assertEquals(320, $this->tool($token, 'list_baki')['total_baki']);
        $this->assertSame([$this->shop->id], array_column($this->tool($token, 'list_shops')['shops'], 'shop_id'));

        foreach (['list_orders', 'list_products', 'sales_summary'] as $name) {
            $this->rpc($token, 'tools/call', ['name' => $name, 'arguments' => ['shop_id' => $this->otherShop->id]])
                ->assertJsonPath('result.isError', true);
        }
        $this->rpc($token, 'tools/call', ['name' => 'delete_order'])->assertJsonPath('error.code', -32602);
    }

    private function order(Shops $shop, string $number, string $status, float $total): Order
    {
        $order = Order::create(['order_number' => $number, 'status' => $status, 'payment_status' => 'unpaid', 'payment_method' => 'cash',
            'customer_name' => 'Rahim', 'customer_phone' => '01700000000', 'subtotal' => $total, 'total' => $total]);
        $order->items()->create(['shop_id' => $shop->id, 'product_name' => 'Rice', 'unit_price' => $total, 'qty' => 1, 'line_total' => $total]);

        return $order;
    }

    private function login(string $password = 'secret-1', string $login = '01711111111'): array
    {
        return ['login' => $login, 'password' => $password, 'action' => 'allow'];
    }

    private function authorizeParams(array $change = []): array
    {
        return $change + [
            'client_id' => 'myzoo-merchant-claude', 'redirect_uri' => self::CALLBACK, 'response_type' => 'code', 'state' => 'st&1',
            'code_challenge' => self::CHALLENGE, 'code_challenge_method' => 'S256', 'resource' => config('merchant_mcp.base_url') . '/api/mcp',
        ];
    }

    private function code(): string
    {
        $url = $this->post('/api/mcp/authorize', $this->authorizeParams() + $this->login())->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith(self::CALLBACK . '?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('st&1', $query['state']);

        return $query['code'];
    }

    private function exchange(string $code, array $change = [])
    {
        return $this->post('/api/mcp/token', $change + ['grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => self::VERIFIER,
            'client_id' => 'myzoo-merchant-claude', 'redirect_uri' => self::CALLBACK]);
    }

    private function refresh(string $token)
    {
        return $this->post('/api/mcp/token', ['grant_type' => 'refresh_token', 'refresh_token' => $token, 'client_id' => 'myzoo-merchant-claude']);
    }

    private function connect(): array
    {
        return $this->exchange($this->code())->assertOk()->json();
    }

    private function rpc(string $token, string $method, array $params = [], array $headers = [])
    {
        return $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 7, 'method' => $method] + ($params ? ['params' => $params] : []),
            $headers + ['Authorization' => "Bearer $token"]);
    }

    private function tool(string $token, string $name, array $arguments = []): array
    {
        $result = $this->rpc($token, 'tools/call', ['name' => $name, 'arguments' => $arguments])->assertOk()->json('result');
        $this->assertFalse($result['isError'], $result['content'][0]['text']);

        return json_decode($result['content'][0]['text'], true);
    }
}
