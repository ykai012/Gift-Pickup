<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class GiftVoucher extends Model
{
    protected $hidden = ['code_digest', 'hmac_key_version'];

    protected $fillable = [
        'public_code',
        'preprinted_card_id',
        'code_digest',
        'hmac_key_version',
        'sale_id',
        'print_batch_id',
        'product_id',
        'status',
        'entitlement_snapshot',
        'expires_at',
        'activated_at',
        'redeemed_at',
        'replacement_for_id',
        'current_redemption_order_id',
    ];

    protected function casts(): array
    {
        return [
            'hmac_key_version' => 'integer',
            'entitlement_snapshot' => 'array',
            'expires_at' => 'immutable_datetime',
            'activated_at' => 'immutable_datetime',
            'redeemed_at' => 'immutable_datetime',
        ];
    }

    public function redemptionOrders(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(RedemptionOrder::class, 'voucher_id');
    }

    public function matchesSecret(\App\Services\VoucherCodeService $codes, string $secret): bool
    {
        if ($this->preprinted_card_id !== null) {
            return preg_match('/^\d{8}$/', $secret) === 1 && $codes->matches(
                $secret, $this->code_digest, (int) $this->hmac_key_version, substr($this->public_code, -8), false);
        }
        return $codes->matches($secret, $this->code_digest, (int) $this->hmac_key_version, $this->public_code);
    }
}
