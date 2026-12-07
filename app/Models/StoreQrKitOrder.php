<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StoreQrKitOrder extends Model
{
    public const STATUSES = ['pending_payment', 'paid', 'printing', 'shipped', 'delivered', 'cancelled'];

    protected $fillable = [
        'order_number',
        'store_id',
        'user_id',
        'quantity',
        'amount',
        'currency',
        'status',
        'payment_status',
        'source',
        'online_payment_id',
        'contact_name',
        'contact_phone',
        'delivery_address',
        'note',
        'admin_note',
        'paid_at',
        'shipped_at',
        'delivered_at',
    ];

    protected $casts = [
        'store_id' => 'integer',
        'user_id' => 'integer',
        'quantity' => 'integer',
        'amount' => 'decimal:2',
        'online_payment_id' => 'integer',
        'paid_at' => 'datetime',
        'shipped_at' => 'datetime',
        'delivered_at' => 'datetime',
    ];

    public function store()
    {
        return $this->belongsTo(Shops::class, 'store_id');
    }

    public function onlinePayment()
    {
        return $this->belongsTo(OnlinePayment::class, 'online_payment_id');
    }

    public static function unitPrice(): float
    {
        return round((float) config('services.qr_kit.price', 500), 2);
    }

    public static function makeOrderNumber(int $storeId): string
    {
        return 'QRK-' . $storeId . '-' . now()->format('ymdHis') . '-' . random_int(100, 999);
    }

    /** Marks the kit paid. Call inside the payment's DB transaction. */
    public function markPaid(?int $onlinePaymentId = null): void
    {
        if ($this->payment_status === 'paid') {
            return;
        }

        $this->update([
            'payment_status' => 'paid',
            'status' => 'paid',
            'paid_at' => $this->paid_at ?: now(),
            'online_payment_id' => $onlinePaymentId ?? $this->online_payment_id,
        ]);
    }
}
