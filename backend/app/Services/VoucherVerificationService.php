<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\GiftVoucher;
use RuntimeException;

final class VoucherVerificationService
{
    public function __construct(
        private readonly VoucherCodeService $codes,
        private readonly VoucherAttemptGuard $attempts,
        private readonly GiftEntitlementService $entitlements,
    ) {
    }

    /**
     * Returns only data that is safe to show after the secret has verified.
     * Before verification all failure paths use the same exception message.
     *
     * @return array{public_code: string, product_name: string, expires_at: string|null, supports_pickup: bool, supports_shipping: bool}
     */
    public function verify(string $publicCode, string $secretCode): array
    {
        $publicCode = strtoupper(trim($publicCode));
        $secretCode = VoucherCodeService::normalize($secretCode);

        if (! preg_match('/^(?:\d{16}|\d{12}|[A-HJ-NP-Z2-9]{12})$/', $publicCode)) {
            throw new RuntimeException('Voucher could not be verified.');
        }

        $voucher = GiftVoucher::query()->where('public_code', $publicCode)->first();
        if (! $voucher) {
            throw new RuntimeException('Voucher could not be verified.');
        }
        $this->attempts->assertAllowed($voucher);

        if (! preg_match('/^(?:\d{8}|[A-HJ-NP-Z2-9]{6}|\d{6}|[A-HJ-NP-Z2-9]{16})$/', $secretCode)
            || $voucher->status !== 'active'
            || ($voucher->expires_at && $voucher->expires_at->isPast())
            || ! $voucher->matchesSecret($this->codes, $secretCode)) {
            $this->attempts->registerFailure($voucher);
            throw new RuntimeException('Voucher could not be verified.');
        }

        $this->attempts->clear($voucher);

        $entitlement = $voucher->entitlement_snapshot ?? [];
        $items = $this->entitlements->items($voucher);

        return [
            'public_code' => $voucher->public_code,
            'product_name' => (string) ($entitlement['product_name'] ?? '礼品'),
            'items' => array_map(static fn (array $item): array => [
                'product_name' => $item['product_name'], 'quantity' => $item['quantity'],
            ], $items),
            'expires_at' => $voucher->expires_at?->toIso8601String(),
            'supports_pickup' => (bool) ($entitlement['supports_pickup'] ?? true),
            'supports_shipping' => (bool) ($entitlement['supports_shipping'] ?? true),
        ];
    }
}
