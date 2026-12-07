<?php

namespace App\Http\Controllers;

use App\Models\Shops;
use App\Models\StoreQrKitOrder;
use App\Service\AmarPayService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Printed store QR + hanger sign, a one-time purchase for merchants.
 * It can also be bought together with a package (see SubscriptionPackageController::subscribe).
 */
class StoreQrKitController extends Controller
{
    private function success($message, $data = null, int $code = 200)
    {
        return response()->json(['status' => 'success', 'message' => $message, 'data' => $data], $code);
    }

    private function failed($message, $errors = null, int $code = 400)
    {
        return response()->json(['status' => 'failed', 'message' => $message, 'errors' => $errors], $code);
    }

    private function isAdmin($user): bool
    {
        if (!$user) {
            return false;
        }

        return in_array('admin', [
            strtolower((string) ($user->role ?? '')),
            strtolower((string) ($user->user_type ?? '')),
        ], true);
    }

    private function ownedStore(Request $request, $storeId): ?Shops
    {
        $store = Shops::find($storeId);
        $user = $request->attributes->get('api_user');

        if (!$store || !$user) {
            return null;
        }

        return $this->isAdmin($user) || (int) $store->user_id === (int) $user->id ? $store : null;
    }

    /** Price, what is included, and this store's kit orders. */
    public function info(Request $request, $storeId)
    {
        $store = $this->ownedStore($request, $storeId);
        if (!$store) {
            return $this->failed('Store not found or access denied', null, 404);
        }

        $orders = StoreQrKitOrder::where('store_id', $store->id)->latest()->limit(20)->get();

        return $this->success('QR & hanger kit fetched successfully', [
            'price' => StoreQrKitOrder::unitPrice(),
            'currency' => 'BDT',
            'items' => ['store_qr', 'hanger'],
            'has_paid_order' => $orders->contains(fn ($o) => $o->payment_status === 'paid'),
            'default_contact' => [
                'name' => $store->shop_name ?: $store->name,
                'phone' => $store->phone,
                'address' => $store->address,
            ],
            'orders' => $orders,
        ]);
    }

    /** Orders a kit on its own and starts its payment. */
    public function order(Request $request, $storeId)
    {
        $store = $this->ownedStore($request, $storeId);
        if (!$store) {
            return $this->failed('Store not found or access denied', null, 404);
        }

        try {
            $validated = $request->validate([
                'contact_name' => ['nullable', 'string', 'max:120'],
                'contact_phone' => ['required', 'string', 'max:30'],
                'delivery_address' => ['required', 'string', 'max:500'],
                'note' => ['nullable', 'string', 'max:500'],
                'return_to' => ['nullable', Rule::in(['merchant_app'])],
            ]);
        } catch (ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        }

        $user = $request->attributes->get('api_user');

        // Reuse an unpaid order instead of piling up abandoned ones.
        $kitOrder = StoreQrKitOrder::where('store_id', $store->id)
            ->where('payment_status', 'unpaid')
            ->where('status', 'pending_payment')
            ->where('source', 'standalone')
            ->latest()
            ->first();

        $attributes = [
            'user_id' => $user?->id,
            'amount' => StoreQrKitOrder::unitPrice(),
            'contact_name' => $validated['contact_name'] ?? ($store->shop_name ?: $store->name),
            'contact_phone' => $validated['contact_phone'],
            'delivery_address' => $validated['delivery_address'],
            'note' => $validated['note'] ?? null,
        ];

        if ($kitOrder) {
            $kitOrder->update($attributes);
        } else {
            $kitOrder = StoreQrKitOrder::create($attributes + [
                'order_number' => StoreQrKitOrder::makeOrderNumber((int) $store->id),
                'store_id' => $store->id,
                'quantity' => 1,
                'currency' => 'BDT',
                'status' => 'pending_payment',
                'payment_status' => 'unpaid',
                'source' => 'standalone',
            ]);
        }

        return AmarPayService::forCheckout()->initiateQrKitPayment(
            $kitOrder,
            $user,
            ($validated['return_to'] ?? null) === 'merchant_app'
        );
    }

    // -------------------------------------------------------------------------
    // Admin
    // -------------------------------------------------------------------------

    public function adminIndex(Request $request)
    {
        if (!$this->isAdmin($request->attributes->get('api_user'))) {
            return $this->failed('Admin access required', null, 403);
        }

        $query = StoreQrKitOrder::with('store:id,name,shop_name,slug,phone')->latest();
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        if ($request->filled('payment_status')) {
            $query->where('payment_status', $request->query('payment_status'));
        }

        return $this->success('QR & hanger orders fetched successfully', $query->paginate((int) $request->get('per_page', 20)));
    }

    public function adminUpdateStatus(Request $request, $id)
    {
        if (!$this->isAdmin($request->attributes->get('api_user'))) {
            return $this->failed('Admin access required', null, 403);
        }

        $kitOrder = StoreQrKitOrder::find($id);
        if (!$kitOrder) {
            return $this->failed('QR & hanger order not found', null, 404);
        }

        try {
            $validated = $request->validate([
                'status' => ['required', Rule::in(['printing', 'shipped', 'delivered', 'cancelled'])],
                'admin_note' => ['nullable', 'string', 'max:1000'],
            ]);
        } catch (ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        }

        if ($kitOrder->payment_status !== 'paid' && $validated['status'] !== 'cancelled') {
            return $this->failed('The order is not paid yet', null, 409);
        }

        $kitOrder->update([
            'status' => $validated['status'],
            'admin_note' => $validated['admin_note'] ?? $kitOrder->admin_note,
            'shipped_at' => $validated['status'] === 'shipped' ? ($kitOrder->shipped_at ?: now()) : $kitOrder->shipped_at,
            'delivered_at' => $validated['status'] === 'delivered' ? ($kitOrder->delivered_at ?: now()) : $kitOrder->delivered_at,
        ]);

        return $this->success('QR & hanger order updated', $kitOrder->fresh());
    }
}
