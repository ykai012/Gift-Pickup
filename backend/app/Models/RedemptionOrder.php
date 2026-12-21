<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class RedemptionOrder extends Model
{
    // Controllers must use explicit allowlisted response fields, not serialize
    // this model. Encrypted casts decrypt on access and are not an API ACL.
    protected $hidden = [
        'access_token_digest', 'request_fingerprint', 'idempotency_key',
        'access_token_expires_at',
        'pickup_code_digest', 'pickup_code_key_version',
        'recipient_name', 'recipient_phone', 'shipping_address',
    ];

    protected $fillable = [
        'order_no',
        'idempotency_key',
        'request_fingerprint',
        'access_token_digest',
        'access_token_expires_at',
        'voucher_id',
        'product_id',
        'fulfillment_store_id',
        'pickup_store_id',
        'delivery_method',
        'recipient_name',
        'recipient_phone',
        'shipping_address',
        'status',
        'package_weight_grams',
        'surcharge_due_cents',
        'surcharge_paid_cents',
        'pickup_code_digest',
        'pickup_code_key_version',
        'carrier_code',
        'tracking_number',
        'prepared_at',
        'shipped_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'recipient_name' => 'encrypted',
            'recipient_phone' => 'encrypted',
            'shipping_address' => 'encrypted',
            'package_weight_grams' => 'integer',
            'surcharge_due_cents' => 'integer',
            'surcharge_paid_cents' => 'integer',
            'access_token_expires_at' => 'immutable_datetime',
            'pickup_code_key_version' => 'integer',
            'prepared_at' => 'immutable_datetime',
            'shipped_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    public function fulfillmentStore(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'fulfillment_store_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(RedemptionOrderItem::class);
    }
}
