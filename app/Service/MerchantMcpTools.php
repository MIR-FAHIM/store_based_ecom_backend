<?php

namespace App\Service;

use App\Http\Controllers\ReportController;
use App\Models\CustomerPreferenceStore;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shops;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** What Claude may read. Every query is limited to the merchant's own active shops. */
class MerchantMcpTools
{
    private const LOW_STOCK_DEFAULT = 5;

    private const METHODS = [
        'list_shops' => 'listShops',
        'list_orders' => 'listOrders',
        'get_order' => 'getOrder',
        'sales_summary' => 'salesSummary',
        'list_products' => 'listProducts',
        'list_baki' => 'listBaki',
    ];

    public function has(string $name): bool
    {
        return isset(self::METHODS[$name]);
    }

    public function call(string $name, array $arguments, User $user): array
    {
        $shops = Shops::where('user_id', $user->id)->where('status', 'active')->orderBy('id')->get();

        return $this->{self::METHODS[$name]}($arguments, $user, $shops);
    }

    public function definitions(): array
    {
        $shop = ['type' => 'integer', 'description' => 'Only this shop (id from list_shops). Leave out for all of the merchant\'s shops.'];
        $page = ['type' => 'integer', 'minimum' => 1, 'description' => 'Page number, starting at 1.'];
        $limit = ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'Results per page, 10 if left out.'];
        $from = ['type' => 'string', 'description' => 'First day, YYYY-MM-DD, Bangladesh time.'];
        $to = ['type' => 'string', 'description' => 'Last day (included), YYYY-MM-DD, Bangladesh time.'];

        return [
            $this->tool('list_shops', 'List my shops', 'List the merchant\'s active shops with their ids.', []),
            $this->tool('list_orders', 'List orders', 'List the shop\'s orders, newest first. Use it for "my last orders", orders of a day, or orders with a status.', [
                'shop_id' => $shop,
                'status' => ['type' => 'string', 'description' => 'For example Pending, Confirmed, Completed or Cancelled. Upper and lower case do not matter.'],
                'search' => ['type' => 'string', 'description' => 'Part of an order number, customer name or phone.'],
                'from' => $from, 'to' => $to, 'limit' => $limit, 'page' => $page,
            ]),
            $this->tool('get_order', 'Show one order', 'Show one order with its items, customer contact, address and payment.', [
                'order_number' => ['type' => 'string', 'description' => 'The order number as shown in list_orders.'],
            ], ['order_number']),
            $this->tool('sales_summary', 'Sales and cash summary', 'Order count and value, cash drawer, digital payments, expenses and baki for one shop and period.', [
                'shop_id' => ['type' => 'integer', 'description' => 'Shop id from list_shops. Needed only when the merchant has more than one shop.'],
                'period' => ['type' => 'string', 'enum' => ['today', 'yesterday', 'this_week', 'this_month', 'custom'], 'description' => 'Today if left out. Use custom with from and to.'],
                'from' => $from, 'to' => $to,
            ]),
            $this->tool('list_products', 'List products and stock', 'List products with price and stock. Use stock=low or stock=out to find what to reorder.', [
                'shop_id' => $shop,
                'search' => ['type' => 'string', 'description' => 'Part of the product name.'],
                'stock' => ['type' => 'string', 'enum' => ['all', 'low', 'out'], 'description' => 'all if left out.'],
                'limit' => $limit, 'page' => $page,
            ]),
            $this->tool('list_baki', 'List customer dues (baki)', 'List customers who owe the merchant money, largest due first, with the total.', [
                'search' => ['type' => 'string', 'description' => 'Part of the customer\'s name or phone.'],
                'limit' => $limit, 'page' => $page,
            ]),
        ];
    }

    private function tool(string $name, string $title, string $description, array $properties, array $required = []): array
    {
        $schema = ['type' => 'object', 'properties' => (object) $properties, 'additionalProperties' => false];
        if ($required) {
            $schema['required'] = $required;
        }

        return [
            'name' => $name,
            'title' => $title,
            'description' => $description,
            'inputSchema' => $schema,
            'annotations' => ['title' => $title, 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
        ];
    }

    private function listShops(array $arguments, User $user, Collection $shops): array
    {
        return ['shops' => $shops->map(fn ($shop) => [
            'shop_id' => $shop->id,
            'name' => $this->shopName($shop),
            'address' => $shop->address,
            'phone' => $shop->phone,
        ])->all()];
    }

    private function listOrders(array $arguments, User $user, Collection $shops): array
    {
        $input = $this->validate($arguments, $shops, [
            'status' => ['nullable', 'string', 'max:50'],
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $shopIds = $this->shopIds($input, $shops);

        $orders = $this->ordersOf($shopIds)
            ->when($input['status'] ?? null, fn ($q, $status) => $q->whereRaw('LOWER(status) = ?', [mb_strtolower(trim($status))]))
            ->when($input['search'] ?? null, function ($q, $search) {
                $like = $this->like($search);
                $q->where(fn ($w) => $w->where('order_number', 'like', $like)
                    ->orWhere('customer_name', 'like', $like)
                    ->orWhere('customer_phone', 'like', $like));
            })
            ->when($input['from'] ?? null, fn ($q, $day) => $q->where('created_at', '>=', Carbon::parse($day)->startOfDay()))
            ->when($input['to'] ?? null, fn ($q, $day) => $q->where('created_at', '<=', Carbon::parse($day)->endOfDay()))
            ->with(['items', 'user:id,name,phone'])
            ->latest()->orderByDesc('id')
            ->paginate($input['limit'] ?? 10, ['*'], 'page', $input['page'] ?? 1);

        return [
            'total_orders' => $orders->total(),
            'page' => $orders->currentPage(),
            'last_page' => $orders->lastPage(),
            'orders' => collect($orders->items())->map(fn ($order) => $this->orderRow($order, $shopIds, $shops))->all(),
        ];
    }

    private function getOrder(array $arguments, User $user, Collection $shops): array
    {
        $input = $this->validate($arguments, $shops, ['order_number' => ['required', 'string', 'max:100']]);
        $shopIds = $shops->pluck('id')->all();
        $number = ltrim(trim($input['order_number']), '#');

        $order = $this->ordersOf($shopIds)
            ->where(fn ($q) => $q->where('order_number', $number)
                ->when(ctype_digit($number), fn ($w) => $w->orWhere('id', $number)))
            ->with(['items', 'user:id,name,phone'])
            ->orderByRaw('CASE WHEN order_number = ? THEN 0 ELSE 1 END', [$number])
            ->first();

        if (!$order) {
            return ['found' => false, 'message' => 'No order with this number in the merchant\'s shops.'];
        }

        $ours = $order->items->whereIn('shop_id', $shopIds);

        return $this->orderRow($order, $shopIds, $shops) + [
            'customer_phone' => $order->customer_phone ?: $order->user?->phone,
            'address' => implode(', ', array_filter([$order->shipping_address, $order->area, $order->zone, $order->district])) ?: null,
            'note' => $order->note,
            'items' => $ours->map(fn ($item) => [
                'product' => $item->product_name,
                'quantity' => $item->qty,
                'unit_price' => $item->unit_price,
                'line_total' => $item->line_total,
                'status' => $item->status,
            ])->values()->all(),
        ] + ($ours->count() === $order->items->count() ? [
            'subtotal' => $order->subtotal,
            'delivery_charge' => $order->shipping_fee,
            'discount' => $order->discount,
            'paid' => $order->paid_amount,
            'due' => $order->due_amount,
        ] : []);
    }

    private function salesSummary(array $arguments, User $user, Collection $shops): array
    {
        $input = $this->validate($arguments, $shops, [
            'period' => ['nullable', Rule::in(['today', 'yesterday', 'this_week', 'this_month', 'custom'])],
            'from' => ['nullable', 'required_if:period,custom', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_if:period,custom', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        if ($shops->count() > 1 && empty($input['shop_id'])) {
            return ['message' => 'Choose one shop_id.'] + $this->listShops([], $user, $shops);
        }

        $shop = empty($input['shop_id']) ? $shops->first() : $shops->firstWhere('id', $input['shop_id']);
        $now = Carbon::now('Asia/Dhaka');
        [$from, $to] = match ($input['period'] ?? (isset($input['from'], $input['to']) ? 'custom' : 'today')) {
            'yesterday' => [$now->copy()->subDay(), $now->copy()->subDay()],
            'this_week' => [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()],
            'this_month' => [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
            'custom' => [Carbon::parse($input['from']), Carbon::parse($input['to'])],
            default => [$now->copy(), $now->copy()],
        };

        // The same numbers as the cash report in the app.
        $report = app(ReportController::class)->calculateShopFinancialSummary($shop->id, $from->toDateString(), $to->toDateString());

        $byStatus = $this->ordersOf([$shop->id])
            ->whereBetween('created_at', [Carbon::parse($from->toDateString())->startOfDay(), Carbon::parse($to->toDateString())->endOfDay()])
            ->selectRaw('status, COUNT(*) as orders, SUM(total) as value')
            ->groupBy('status')
            ->get();

        return [
            'shop' => $this->shopName($shop),
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'orders' => (int) $byStatus->sum('orders'),
            'orders_by_status' => $byStatus->map(fn ($row) => [
                'status' => $row->status,
                'orders' => (int) $row->orders,
                'value' => round((float) $row->value, 2),
            ])->values()->all(),
            'summary' => $report['kpi_cards'],
            'cash_in' => $report['cash_formula']['cash_in'],
            'cash_out' => $report['cash_formula']['cash_out'],
        ];
    }

    private function listProducts(array $arguments, User $user, Collection $shops): array
    {
        $input = $this->validate($arguments, $shops, [
            'search' => ['nullable', 'string', 'max:100'],
            'stock' => ['nullable', Rule::in(['all', 'low', 'out'])],
        ]);
        $stock = $input['stock'] ?? 'all';

        $products = Product::whereIn('shop_id', $this->shopIds($input, $shops))
            ->when($input['search'] ?? null, fn ($q, $search) => $q->where('name', 'like', $this->like($search)))
            ->when($stock === 'out', fn ($q) => $q->where(fn ($w) => $w->whereNull('current_stock')->orWhere('current_stock', '<=', 0)))
            ->when($stock === 'low', fn ($q) => $q->where('current_stock', '>', 0)
                ->whereRaw('current_stock <= COALESCE(NULLIF(low_stock_quantity, 0), ?)', [self::LOW_STOCK_DEFAULT]))
            ->when($stock === 'all', fn ($q) => $q->latest(), fn ($q) => $q->orderBy('current_stock'))
            ->orderByDesc('id')
            ->paginate($input['limit'] ?? 10, ['*'], 'page', $input['page'] ?? 1);

        return [
            'total_products' => $products->total(),
            'page' => $products->currentPage(),
            'last_page' => $products->lastPage(),
            'products' => collect($products->items())->map(fn ($product) => [
                'product_id' => $product->id,
                'name' => $product->name,
                'shop' => $this->shopName($shops->firstWhere('id', $product->shop_id)),
                'price' => (float) $product->unit_price,
                'stock' => (int) $product->current_stock,
                'unit' => $product->unit,
                'published' => (bool) $product->published,
            ])->all(),
        ];
    }

    private function listBaki(array $arguments, User $user, Collection $shops): array
    {
        $input = $this->validate($arguments, $shops, ['search' => ['nullable', 'string', 'max:100']]);
        $dues = CustomerPreferenceStore::where('seller_id', $user->id)->where('total_baki', '>', 0);

        $rows = (clone $dues)
            ->when($input['search'] ?? null, fn ($q, $search) => $q->whereHas('customer', fn ($c) => $c
                ->where('name', 'like', $this->like($search))->orWhere('phone', 'like', $this->like($search))))
            ->with('customer:id,name,phone')
            ->orderByDesc('total_baki')->orderBy('id')
            ->paginate($input['limit'] ?? 10, ['*'], 'page', $input['page'] ?? 1);

        return [
            'total_baki' => round((float) $dues->sum('total_baki'), 2),
            'customers_found' => $rows->total(),
            'page' => $rows->currentPage(),
            'last_page' => $rows->lastPage(),
            'customers' => collect($rows->items())->map(fn ($row) => [
                'name' => $row->customer?->name,
                'phone' => $row->customer?->phone,
                'baki' => $row->total_baki,
            ])->all(),
        ];
    }

    private function orderRow(Order $order, array $shopIds, Collection $shops): array
    {
        $ours = $order->items->whereIn('shop_id', $shopIds);

        return [
            'order_number' => $order->order_number ?: (string) $order->id,
            'ordered_at' => $order->created_at?->timezone('Asia/Dhaka')->format('Y-m-d H:i'),
            'shop' => $this->shopName($shops->firstWhere('id', $ours->first()?->shop_id)),
            'customer' => $order->customer_name ?: $order->user?->name,
            'status' => $order->status,
            'payment_status' => $order->payment_status,
            'payment_method' => $order->payment_method,
            'item_count' => (int) $ours->sum('qty'),
            // An order can also hold another shop's items: count only ours then.
            'total' => $ours->count() === $order->items->count()
                ? $order->total
                : round((float) $ours->sum('line_total'), 2),
        ];
    }

    private function ordersOf(array $shopIds)
    {
        return Order::whereHas('items', fn ($q) => $q->whereIn('shop_id', $shopIds));
    }

    private function shopIds(array $input, Collection $shops): array
    {
        return empty($input['shop_id']) ? $shops->pluck('id')->all() : [(int) $input['shop_id']];
    }

    private function shopName(?Shops $shop): ?string
    {
        return $shop ? ($shop->shop_name ?: $shop->name) : null;
    }

    private function like(string $search): string
    {
        return '%' . addcslashes(trim($search), '%_\\') . '%';
    }

    private function validate(array $arguments, Collection $shops, array $rules): array
    {
        return Validator::make($arguments, $rules + [
            'shop_id' => ['nullable', 'integer', Rule::in($shops->pluck('id')->all())],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ], ['shop_id.in' => 'This shop does not belong to the signed-in merchant. Use an id from list_shops.'])->validate();
    }
}
