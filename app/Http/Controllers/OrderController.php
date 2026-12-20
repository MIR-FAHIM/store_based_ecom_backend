<?php

namespace App\Http\Controllers;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Transaction;
use App\Models\OrderItem;
use App\Models\Shops;
use App\Models\ShippingCost;
use App\Models\User;
use App\Service\ChatService;
use App\Service\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Carbon\Carbon;

class OrderController extends Controller
{
    private function success($message, $data = null, int $code = 200)
    {
        return response()->json([
            'status' => 'success',
            'message' => $message,
            'data' => $data
        ], $code);
    }

    private function failed($message, $errors = null, int $code = 400)
    {
        return response()->json([
            'status' => 'failed',
            'message' => $message,
            'errors' => $errors
        ], $code);
    }

    /**
     * POST /orders/checkout
     * Body: user_id, customer_name, customer_phone, shipping_address, zone, district, area, lat, lon, note
     *
     * Converts ACTIVE cart -> order + order_items in ONE DB transaction
     */
    public function checkout(Request $request)
    {
        return $this->checkOutWithDeliveryCharge($request);
    }

    /**
     * POST /orders/checkout
        * Body: user_id, is_outside_dhaka (0: Inside Dhaka, 1: Outside Dhaka, 2: Free/No Delivery Charge), customer_name, customer_phone, shipping_address, zone, district, area, lat, lon, note
     *
     * Converts ACTIVE cart -> order + order_items in ONE DB transaction
     * and splits the delivery charge across all shop orders.
     */
    public function checkOutWithDeliveryCharge(Request $request)
    {
        try {
            $validated = $request->validate([
                'user_id' => ['required', 'integer', 'exists:users,id'],
                // is_outside_dhaka values: 0 = Inside Dhaka (60), 1 = Outside Dhaka (120), 2 = No delivery charge (0)
                'is_outside_dhaka' => ['nullable', 'integer', 'in:0,1,2'],
                'user_address_id' => ['nullable', 'integer',],

                'customer_name' => ['nullable', 'string', 'max:255'],
                'customer_phone' => ['nullable', 'string', 'max:50'],
                'shipping_address' => ['nullable', 'string', 'max:1000'],

                'zone' => ['nullable', 'string', 'max:5000'],
                'district' => ['nullable', 'string', 'max:5000'],
                'area' => ['nullable', 'string', 'max:100'],
                'lat' => ['nullable', 'numeric'],
                'lon' => ['nullable', 'numeric'],

                'note' => ['nullable', 'string'],
                'platform' => ['nullable', 'string'],

                // Admin POS only: the real courier charge and a manual discount.
                // Ignored for everyone else, so customers cannot set their own fees.
                'shipping_cost' => ['nullable', 'numeric', 'min:0', 'max:100000'],
                'discount' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            ]);

            $isAdmin = $this->isAdminRequest($request);

            $cart = Cart::where('user_id', $validated['user_id'])
                ->where('status', 'active')
                ->latest()
                ->first();

            if (!$cart) {
                return $this->failed('Active cart not found', null, 404);
            }

            $cartItems = CartItem::with(['product'])
                ->where('cart_id', $cart->id)
                ->get();

            if ($cartItems->count() === 0) {
                return $this->failed('Cart is empty', null, 409);
            }

            DB::beginTransaction();

            $shippingFee = $this->resolveBaseShippingFee($validated);
            if ($isAdmin && isset($validated['shipping_cost'])) {
                $shippingFee = round((float) $validated['shipping_cost'], 2);
            }
            $requestedDiscount = $isAdmin ? round((float) ($validated['discount'] ?? 0), 2) : 0.0;

            // Group cart items by the resolved shop key so one shop always becomes one order.
            $groupedItems = $cartItems->groupBy(function ($cartItem) {
                return $this->resolveCartItemShopId($cartItem) ?? 'unknown';
            });
            $shopIds = $groupedItems->keys()->filter(fn ($shopId) => $shopId !== 'unknown')->values();
            if ($shopIds->isNotEmpty()) {
                $shops = Shops::whereKey($shopIds->all())->orderBy('id')->lockForUpdate()->get(['id', 'status']);
                if ($shops->count() !== $shopIds->count() || $shops->contains(fn (Shops $shop) => $shop->status !== 'active')) {
                    DB::rollBack();
                    return $this->failed('A store in this cart is currently unavailable', null, 409);
                }
            }

            $shippingShares = $this->splitAmountAcrossOrders($shippingFee, $groupedItems->count());

            // Split the discount across shop orders by size, never taking an order below zero.
            $grossPerOrder = [];
            $index = 0;
            foreach ($groupedItems as $shopItems) {
                $grossPerOrder[] = round($shopItems->sum(fn ($ci) => (float) ($ci->line_total ?? 0)) + ($shippingShares[$index] ?? 0), 2);
                $index++;
            }
            $discountShares = $this->splitDiscountAcrossOrders($requestedDiscount, $grossPerOrder);

            $orders = [];
            $orderIndex = 0;
            $paymentGroupId = 'PAYGRP-' . date('Ymd') . '-' . strtoupper(Str::random(8));
            $totalPayable = 0;

            foreach ($groupedItems as $shopId => $shopItems) {
                // Recalculate subtotal for this shop's items
                $subtotal = 0;
                foreach ($shopItems as $ci) {
                    $subtotal += (float) ($ci->line_total ?? 0);
                }
                $shippingShare = $shippingShares[$orderIndex] ?? 0;
                $discount = $discountShares[$orderIndex] ?? 0;
                $total = round(($subtotal + $shippingShare) - $discount, 2);

                // Generate a unique order_number per order
                $orderNumber = 'ORD-' . date('Ymd') . '-' . strtoupper(Str::random(6));

                $order = Order::create([
                    'user_id' => $validated['user_id'],
                    'order_number' => $orderNumber,
                    'payment_group_id' => $paymentGroupId,

                    'status' => 'pending',
                    'payment_status' => 'unpaid',

                    'customer_name' => $validated['customer_name'] ?? null,
                    'customer_phone' => $validated['customer_phone'] ?? null,
                    'shipping_address' => $validated['shipping_address'] ?? null,

                    'zone' => $validated['zone'] ?? null,
                    'district' => $validated['district'] ?? null,
                    'user_address_id' => $validated['user_address_id'] ?? null,
                    'area' => $validated['area'] ?? null,
                    'lat' => $validated['lat'] ?? null,
                    'lon' => $validated['lon'] ?? null,

                    'subtotal' => round($subtotal, 2),
                    'shipping_fee' => $shippingShare,
                    'discount' => $discount,
                    'total' => $total,

                    'note' => $validated['note'] ?? null,
                    'platform' => $validated['platform'] ?? null,
                ]);

                foreach ($shopItems as $ci) {
                    $product = $ci->product;
                    $resolvedShopId = $this->resolveCartItemShopId($ci);

                    OrderItem::create([
                        'order_id' => $order->id,
                        'product_id' => $ci->product_id,
                        'shop_id' => $resolvedShopId,

                        // Snapshot important product fields
                        'product_name' => $product ? ($product->name ?? null) : null,
                        'sku' => $product ? ($product->sku ?? null) : null,

                        // Snapshot cart-time pricing
                        'unit_price' => $ci->unit_price,
                        'qty' => $ci->qty,
                        'line_total' => $ci->line_total,

                        'status' => 'pending',
                    ]);

                    if ($product) {
                        $product->increment('num_of_sale', max(1, (int) ($ci->qty ?? 1)));
                    }
                }

                $order->load(['items']);
                $orders[] = $order;
                $totalPayable += $total;
                $orderIndex++;
            }

            // Mark cart as checked_out and clear items
            $cart->status = 'checked_out';
            $cart->save();

            CartItem::where('cart_id', $cart->id)->delete();

            DB::commit();

            $this->notifyShopOwnersOfCheckout($orders);

            $smsResult = $this->sendCheckoutConfirmationSms($validated, $orders, $paymentGroupId, $totalPayable);

            return $this->success('Checkout successful. Orders created.', [
                'payment_group_id' => $paymentGroupId,
                'order_ids' => collect($orders)->pluck('id')->values(),
                'total_orders' => count($orders),
                'subtotal' => round(collect($orders)->sum('subtotal'), 2),
                'shipping_fee' => round(collect($orders)->sum('shipping_fee'), 2),
                'discount' => round(collect($orders)->sum('discount'), 2),
                'total_payable' => round($totalPayable, 2),
                'sms' => $smsResult,
                'orders' => $orders,
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            DB::rollBack();
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    private function sendCheckoutConfirmationSms(array $validated, array $orders, string $paymentGroupId, float $totalPayable): array
    {
        $receiver = $validated['customer_phone'] ?? null;

        if (!$receiver && !empty($validated['user_id'])) {
            $receiver = optional(User::find($validated['user_id']))->phone;
        }

        if (!$receiver) {
            return [
                'status' => 'skipped',
                'message' => 'Customer phone number not found',
            ];
        }

        $apiKey = config('services.muthobarta.api_key');
        $baseUrl = rtrim(config('services.muthobarta.base_url'), '/');

        if (!$apiKey || !$baseUrl) {
            return [
                'status' => 'skipped',
                'message' => 'SMS provider is not configured',
            ];
        }

        $orderNumbers = collect($orders)->pluck('order_number')->filter()->values();
        $reference = $orderNumbers->count() === 1
            ? $orderNumbers->first()
            : $paymentGroupId;

        $message = 'MyZoo: Your order ' . $reference . ' has been placed successfully. Total BDT ' . number_format($totalPayable, 2, '.', '') . '. Thank you.';

        try {
            $response = Http::timeout(15)
                ->withHeaders([
                    'Authorization' => $apiKey,
                    'Accept' => 'application/json',
                ])
                ->post($baseUrl . '/send-sms', [
                    'receiver' => $receiver,
                    'message' => $message,
                    'sender_id' => 'MyZoo',
                    'remove_duplicate' => true,
                    'type' => 'order_confirmation',
                ]);

            if ($response->failed()) {
                Log::warning('Checkout confirmation SMS failed', [
                    'receiver' => $receiver,
                    'payment_group_id' => $paymentGroupId,
                    'status' => $response->status(),
                    'response' => $response->json() ?? $response->body(),
                ]);

                return [
                    'status' => 'failed',
                    'message' => 'SMS provider request failed',
                    'provider_status' => $response->status(),
                ];
            }

            return [
                'status' => 'success',
                'message' => 'Order confirmation SMS sent successfully',
                'receiver' => $receiver,
            ];
        } catch (\Throwable $e) {
            Log::warning('Checkout confirmation SMS exception', [
                'receiver' => $receiver,
                'payment_group_id' => $paymentGroupId,
                'error' => $e->getMessage(),
            ]);

            return [
                'status' => 'failed',
                'message' => 'Could not send order confirmation SMS',
            ];
        }
    }

    private function notifyShopOwnersOfCheckout(array $orders): void
    {
        try {
            $notificationService = app(NotificationService::class);

            foreach ($orders as $order) {
                $shopId = $order->items->first()?->shop_id;
                $shop = $shopId
                    ? Shops::with('user')->find($shopId)
                    : null;

                if (!$shop) {
                    Log::warning('Checkout shop push notification skipped', [
                        'order_id' => $order->id,
                        'shop_id' => $shopId,
                        'reason' => 'shop not found',
                    ]);
                    continue;
                }

                $notificationService->createOrderCreated($order, $shop);
            }
        } catch (\Throwable $e) {
            Log::warning('Checkout shop push notification error', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Resolves base shipping fee depending on location / delivery option:
     *  0 = Inside Dhaka (60.0 Tk)
     *  1 = Outside Dhaka (120.0 Tk)
     *  2 = Free Delivery / No delivery charge added (0.0 Tk)
     */
    private function resolveBaseShippingFee(array $validated): float
    {
        $locationFlag = (int) ($validated['is_outside_dhaka'] ?? 0);

        // If is_outside_dhaka = 2, no delivery charge will be added
        if ($locationFlag === 2) {
            return 0.0;
        }

        return ($locationFlag === 1) ? 120.0 : 60.0;
    }

    private function isAdminRequest(Request $request): bool
    {
        $user = $request->attributes->get('api_user');

        return in_array('admin', [
            strtolower((string) ($user?->user_type ?? '')),
            strtolower((string) ($user?->role ?? '')),
        ], true);
    }

    /**
     * Splits a discount across orders in proportion to each order's gross amount.
     * The discount is capped at the combined gross, so no order total goes below zero.
     */
    private function splitDiscountAcrossOrders(float $discount, array $grossPerOrder): array
    {
        $count = count($grossPerOrder);
        $shares = array_fill(0, $count, 0.0);
        $grossCents = array_map(fn ($gross) => max(0, (int) round($gross * 100)), $grossPerOrder);
        $totalGrossCents = array_sum($grossCents);
        $discountCents = min((int) round($discount * 100), $totalGrossCents);

        if ($count === 0 || $discountCents <= 0) {
            return $shares;
        }

        $given = 0;
        $lastWithGross = null;
        foreach ($grossCents as $index => $gross) {
            if ($gross > 0) {
                $lastWithGross = $index;
            }
        }

        foreach ($grossCents as $index => $gross) {
            $share = $index === $lastWithGross
                ? $discountCents - $given
                : intdiv($discountCents * $gross, $totalGrossCents);
            $share = min($share, $gross);
            $shares[$index] = round($share / 100, 2);
            $given += $share;
        }

        return $shares;
    }

    private function resolveCartItemShopId(CartItem $cartItem): ?int
    {
        if (!empty($cartItem->shop_id)) {
            return (int) $cartItem->shop_id;
        }

        return $cartItem->product ? ($cartItem->product->shop_id ? (int) $cartItem->product->shop_id : null) : null;
    }

    private function splitAmountAcrossOrders(float $amount, int $orderCount): array
    {
        if ($orderCount <= 0) {
            return [];
        }

        $totalCents = (int) round($amount * 100);
        $baseShare = intdiv($totalCents, $orderCount);
        $remainder = $totalCents % $orderCount;

        $shares = [];

        for ($index = 0; $index < $orderCount; $index++) {
            $shareCents = $baseShare + ($index < $remainder ? 1 : 0);
            $shares[] = round($shareCents / 100, 2);
        }

        return $shares;
    }

    /**
     * GET /orders/list/{userId}?per_page=20
     * List orders for a customer
     */
    public function listOrdersByUser($userId, Request $request)
    {
        try {
            $perPage = (int) $request->get('per_page', 20);

            $query = Order::where('user_id', $userId)
                ->with(['items.shop', 'userAddress.district', 'userAddress.division']);

            if ($request->filled('store_slug')) {
                $store = Shops::where('slug', $request->query('store_slug'))
                    ->where('status', 'active')
                    ->first();

                if (!$store) {
                    return $this->failed('Store not found or inactive', null, 404);
                }

                $query->whereHas('items', fn ($itemQuery) => $itemQuery->where('shop_id', $store->id));
            }

            $orders = $query->latest()->paginate($perPage);

            foreach ($orders as $order) {
                $firstItem = $order->items->first();
                $shop = $firstItem ? $firstItem->shop : null;
                $order->shop_name = $shop ? ($shop->shop_name ?: $shop->name) : null;
                $order->shop_id   = $shop ? (int) $shop->id : ($firstItem ? (int) $firstItem->shop_id : null);
                $order->shop      = $shop;

                $totalQty = (int) $order->items->sum('qty');
                $itemCount = $order->items->count();
                $order->total_item_count = $totalQty > 0 ? $totalQty : $itemCount;
                $order->total_items = $order->total_item_count;
                $order->items_count = $itemCount;
            }

            return $this->success('Orders fetched successfully', $orders);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
    public function allOrders(Request $request)
    {
        try {
            $perPage = (int) $request->get('per_page', 20);

            $orders = Order::with(['items.shop', 'userAddress.district', 'userAddress.division'])->where('is_active', 1)
                ->latest()
                ->paginate($perPage);

            // Each order belongs to one shop — append shop_name, shop_id, shop object, and item counts
            foreach ($orders as $order) {
                $firstItem = $order->items->first();
                $shop = $firstItem ? $firstItem->shop : null;
                $order->shop_name = $shop ? ($shop->shop_name ?: $shop->name) : null;
                $order->shop_id   = $shop ? (int) $shop->id : ($firstItem ? (int) $firstItem->shop_id : null);
                $order->shop      = $shop;

                $totalQty = (int) $order->items->sum('qty');
                $itemCount = $order->items->count();
                $order->total_item_count = $totalQty > 0 ? $totalQty : $itemCount;
                $order->total_items = $order->total_item_count;
                $order->items_count = $itemCount;
            }

            return $this->success('Orders fetched successfully', $orders);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /orders/completed
     * List all completed orders (admin)
     */
    public function completedOrders(Request $request)
    {
        try {
            $perPage = (int) $request->get('per_page', 20);

            $orders = Order::where('status', 'completed')
                ->with(['items', 'user', 'userAddress.district', 'userAddress.division'])
                ->latest()
                ->paginate($perPage);

            return $this->success('Completed orders fetched successfully', $orders);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /orders/completed/{userId}
     * List completed orders for a specific user
     */
    public function completedOrdersByUser($userId, Request $request)
    {
        try {
            $perPage = (int) $request->get('per_page', 20);

            $orders = Order::where('user_id', $userId)
                ->where('status', 'completed')
                ->with(['items', 'userAddress.district', 'userAddress.division'])
                ->latest()
                ->paginate($perPage);

            return $this->success('User completed orders fetched successfully', $orders);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /orders/shop/{userId}?per_page=20
     * List orders for a shop owned by a user (via shops.user_id -> order_items.shop_id)
     */
    public function listOrdersByShop($userId, Request $request)
    {
        try {
            $perPage = (int) $request->get('per_page', 20);

            $shop = Shops::where('user_id', $userId)->first();
            if (!$shop) {
                return $this->failed('Shop not found for this user', null, 404);
            }

            $items = OrderItem::where('shop_id', $shop->id)
                ->with(['order.user'])
                ->latest()
                ->paginate($perPage);

            return $this->success('Shop order items fetched successfully', $items);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /orders/store/{shopId}/list
     * List full orders with items for a specific shop
     */
    public function listOrdersForStore($shopId, Request $request)
    {
        try {
            $perPage = (int) $request->get('per_page', 20);

            $shop = Shops::find($shopId);
            if (!$shop) {
                return $this->failed('Shop not found', null, 404);
            }

            $orders = Order::whereHas('items', function ($query) use ($shopId) {
                    $query->where('shop_id', $shopId);
                })
                ->with(['items.product', 'user', 'userAddress.district', 'userAddress.division'])
                ->latest()
                ->paginate($perPage);

            foreach ($orders as $order) {
                $order->shop_name = $shop->shop_name ?: $shop->name;
                $order->shop_id = (int) $shop->id;
                $order->shop = $shop;

                $totalQty = (int) $order->items->sum('qty');
                $itemCount = $order->items->count();
                $order->total_item_count = $totalQty > 0 ? $totalQty : $itemCount;
                $order->total_items = $order->total_item_count;
                $order->items_count = $itemCount;
            }

            return $this->success('Store orders fetched successfully', $orders);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /orders/shop/{shopId}/check/{orderId}
     * Check a specific order for a shop (via order_items.shop_id)
     */
    public function checkShopOrder($shopId, $orderId)
    {
        try {
            $order = Order::where('id', $orderId)
                ->whereHas('items', function ($query) use ($shopId) {
                    $query->where('shop_id', $shopId);
                })
                ->with([
                    'items' => function ($query) use ($shopId) {
                        $query->where('shop_id', $shopId);
                    },
                    'user',
                ])
                ->first();

            if (!$order) {
                return $this->failed('Order not found for this shop', null, 404);
            }

            return $this->success('Order fetched successfully', $order);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /orders/shop/{shopId}/user/{userId}?per_page=20
     * or GET /orders/user-orders-by-shop?shop_id={shopId}&user_id={userId}
     * List orders of a specific user for a specific shop
     */
    public function listOrdersByShopAndUser(Request $request, $shopId = null, $userId = null)
    {
        try {
            $shopId = (int) ($shopId ?: $request->route('shopId') ?: $request->route('shop_id') ?: $request->get('shop_id'));
            $userId = (int) ($userId ?: $request->route('userId') ?: $request->route('user_id') ?: $request->get('user_id'));

            if (!$shopId) {
                return $this->failed('shop_id is required', null, 422);
            }

            if (!$userId) {
                return $this->failed('user_id is required', null, 422);
            }

            $shop = Shops::find($shopId);
            if (!$shop) {
                return $this->failed('Shop not found', null, 404);
            }

            $user = User::find($userId);
            if (!$user) {
                return $this->failed('User not found', null, 404);
            }

            $perPage = (int) $request->get('per_page', 20);

            $query = Order::where('user_id', $userId)
                ->whereHas('items', function ($query) use ($shopId) {
                    $query->where('shop_id', $shopId);
                })
                ->with([
                    'items' => function ($query) use ($shopId) {
                        $query->where('shop_id', $shopId)->with('product');
                    },
                    'user',
                    'userAddress.district',
                    'userAddress.division',
                ]);

            if ($request->filled('status')) {
                $query->where('status', $request->query('status'));
            }

            if ($request->filled('payment_status')) {
                $query->where('payment_status', $request->query('payment_status'));
            }

            $orders = $query->latest()->paginate($perPage);

            foreach ($orders as $order) {
                $order->shop_name = $shop->name ?? $shop->shop_name;
                $order->shop_id = (int) $shop->id;
            }

            return $this->success('Shop user orders fetched successfully', $orders);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /orders/shop/{shopId}/report
     */
    public function shopOrderReport($shopId)
    {
        try {
            $shop = Shops::find($shopId);
            if (!$shop) {
                return $this->failed('Shop not found', null, 404);
            }

            $today = Carbon::today();
            $yesterday = Carbon::yesterday();

            $countOrdersBetween = function ($startDate, $endDate) use ($shopId) {
                return Order::whereHas('items', function ($query) use ($shopId) {
                        $query->where('shop_id', $shopId);
                    })
                    ->whereBetween('created_at', [$startDate, $endDate])
                    ->distinct('orders.id')
                    ->count('orders.id');
            };

            return $this->success('Shop order report fetched successfully', [
                'shop_id' => (int) $shop->id,
                'today_total_order' => $countOrdersBetween($today->copy()->startOfDay(), $today->copy()->endOfDay()),
                'yesterday_total_order' => $countOrdersBetween($yesterday->copy()->startOfDay(), $yesterday->copy()->endOfDay()),
                'last_week_total_order' => $countOrdersBetween(now()->subDays(7)->startOfDay(), now()->endOfDay()),
                'last_month_total_order' => $countOrdersBetween(now()->subDays(30)->startOfDay(), now()->endOfDay()),
            ]);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /orders/details/{id}
     */
    public function getOrderDetails($id)
    {
        try {
            $order = Order::with(['items.shop', 'deliveryMan.deliveryMan', 'userAddress.district', 'userAddress.division'])->find($id);

            if (!$order) {
                return $this->failed('Order not found', null, 404);
            }

            return $this->success('Order fetched successfully', $order);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * PATCH /orders/inactive/{id}
     */
    public function inactiveOrder($id)
    {
        try {
            $order = Order::find($id);

            if (!$order) {
                return $this->failed('Order not found', null, 404);
            }

            $order->is_active = 0;
            $order->save();

            return $this->success('Order marked inactive successfully', $order);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * PATCH /orders/status/{id}
     * Body: status
     */
    public function updateOrderStatus(Request $request, $id)
    {
        try {
            $order = Order::with(['user', 'items.shop'])->find($id);
            if (!$order) {
                return $this->failed('Order not found', null, 404);
            }

            if ($order->status === 'completed') {
                return $this->failed('Order is already completed and cannot be updated', null);
            }

            $oldStatus = (string) $order->status;

            $validated = $request->validate([
                'status' => ['required', 'string', 'max:50'],
            ]);

            $order->status = $validated['status'];
            $order->save();

            $shopId = OrderItem::where('order_id', $order->id)->value('shop_id');
            $shop = $shopId ? Shops::find($shopId) : null;
            app(NotificationService::class)->createOrderStatusChanged(
                $order,
                $oldStatus,
                $validated['status'],
                $shop
            );

            try {
                app(ChatService::class)->createOrderStatusMessage($order, $validated['status']);
            } catch (\Throwable $chatException) {
                Log::warning('Could not create order status chat message', [
                    'order_id' => $order->id,
                    'status' => $validated['status'],
                    'error' => $chatException->getMessage(),
                ]);
            }

            if ($validated['status'] === 'completed') {
                // Also update all order items to completed
                DB::transaction(function () use ($order) {
                    $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
                    if ($lockedOrder->payment_status === 'paid' || $lockedOrder->platform === 'pos'
                        || $lockedOrder->order_type === 'pos'
                        || !in_array($lockedOrder->payment_method, [null, '', 'cash'], true)) {
                        return;
                    }

                    $onlineAttempt = \App\Models\OnlinePayment::where('payment_type', 'order')
                        ->whereIn('status', ['initiated', 'pending'])
                        ->where(fn ($query) => $query->where('order_id', $lockedOrder->id)
                            ->orWhereJsonContains('order_ids', (int) $lockedOrder->id))
                        ->exists();
                    if ($onlineAttempt) {
                        return;
                    }

                    $lockedOrder->update([
                        'payment_status' => 'paid',
                        'payment_method' => 'cash',
                        'paid_amount' => $lockedOrder->total,
                        'due_amount' => 0,
                    ]);
                    Transaction::firstOrCreate([
                        'source' => 'cod',
                        'order_id' => $lockedOrder->id,
                        'type' => 'order_payment',
                    ], [
                        'amount' => $lockedOrder->total,
                        'trx_type' => 'credit',
                        'status' => 'completed',
                        'note' => 'Payment received for order #' . $lockedOrder->order_number,
                    ]);
                });
                $order->refresh();
                OrderItem::where('order_id', $order->id)
                    ->update(['status' => 'completed']);

                // Reward Race System Integration
                app(\App\Service\RewardRaceService::class)->processOrderPoints($order);
            } else if ($validated['status'] === 'cancelled') {
                // Reward Race System Integration
                app(\App\Service\RewardRaceService::class)->reverseOrderPoints($order);
            }

            return $this->success('Order status updated successfully', $order);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * PATCH /orders/item/status/{id}
     * Body: status
     */
    public function updateOrderItemStatus(Request $request, $id)
    {
        try {
            $item = OrderItem::find($id);
            if (!$item) {
                return $this->failed('Order item not found', null, 404);
            }

            $validated = $request->validate([
                'status' => ['required', 'string', 'max:50'],
            ]);

            $item->status = $validated['status'];
            $item->save();

            try {
                $item->loadMissing('order');
                if ($item->order) {
                    app(ChatService::class)->createOrderStatusMessage($item->order, $validated['status'], $item->shop_id);
                }
            } catch (\Throwable $chatException) {
                Log::warning('Could not create order item status chat message', [
                    'order_item_id' => $item->id,
                    'order_id' => $item->order_id,
                    'shop_id' => $item->shop_id,
                    'status' => $validated['status'],
                    'error' => $chatException->getMessage(),
                ]);
            }

            return $this->success('Order item status updated successfully', $item);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /orders/pending-count
     * GET /orders/pending-count/{shopId}
     * GET /seller/stores/{storeId}/orders/pending-count
     * Params: shop_id, user_id, customer_id, vendor_id, status
     */
    public function getPendingOrderCount(Request $request, $shopId = null)
    {
        try {
            $shopId = (int) ($shopId ?: $request->route('shopId') ?: $request->route('storeId') ?: $request->route('shop_id') ?: $request->get('shop_id'));
            $userId = (int) ($request->get('user_id') ?: $request->get('customer_id'));
            $vendorId = (int) $request->get('vendor_id');
            $targetStatus = strtolower((string) $request->get('status', 'pending'));

            $hasShopIdColumn = Schema::hasColumn('orders', 'shop_id');

            $query = Order::query();

            // Filter by Status
            $query->where(function ($q) use ($targetStatus) {
                $q->where('status', $targetStatus)
                  ->orWhere('status', strtolower($targetStatus));
            });

            // Filter by Shop
            if ($shopId > 0) {
                $query->where(function ($q) use ($shopId, $hasShopIdColumn) {
                    if ($hasShopIdColumn) {
                        $q->where('shop_id', $shopId)
                          ->orWhereHas('items', fn ($iq) => $iq->where('shop_id', $shopId));
                    } else {
                        $q->whereHas('items', fn ($iq) => $iq->where('shop_id', $shopId));
                    }
                });
            }

            // Filter by Vendor (User ID of Shop Owner)
            if ($vendorId > 0) {
                $vendorShopIds = Shops::where('user_id', $vendorId)->pluck('id');
                if ($vendorShopIds->isNotEmpty()) {
                    $query->whereHas('items', fn ($iq) => $iq->whereIn('shop_id', $vendorShopIds));
                }
            }

            // Filter by Customer/User
            if ($userId > 0) {
                $query->where('user_id', $userId);
            }

            $count = (int) $query->count();

            return $this->success('Pending order count fetched successfully', [
                'pending_order_count' => $count,
                'pending_orders_count' => $count,
                'count' => $count,
                'status' => $targetStatus,
                'shop_id' => $shopId > 0 ? $shopId : null,
                'user_id' => $userId > 0 ? $userId : null,
            ]);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
}
