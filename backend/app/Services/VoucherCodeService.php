<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * Generates new six-character alphanumeric voucher secrets and verifies legacy trial codes.
 * Never log or persist the plaintext code returned by generate().
 */
final class VoucherCodeService
{
    /** Alphabet retained for identifiers and compatibility with issued trial codes. */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    private const LEGACY_CODE_LENGTH = 16;
    private const PICKUP_CODE_LENGTH = 6;
    private const CODE_LENGTH = 6;

    public function generate(): string
    {
        $bytes = random_bytes(self::CODE_LENGTH);
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::ALPHABET[ord($bytes[$i]) & 31];
        }
        return $code;
    }

    /** Short numeric bearer code shown to the recipient for store pickup. */
    public function generatePickupCode(): string
    {
        return str_pad((string) random_int(0, 999999), self::PICKUP_CODE_LENGTH, '0', STR_PAD_LEFT);
    }

    public function generatePublicCode(): string
    {
        return str_pad((string) random_int(0, 999999999999), 12, '0', STR_PAD_LEFT);
    }

    public function generateCardPart(): string
    {
        return str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
    }

    public function generateFactorySecret(): string
    {
        return $this->generateCardPart();
    }

    public function currentKeyVersion(): int
    {
        return (int) config('security.voucher_hmac_current_version', 1);
    }

    /**
     * Return the value stored in the database, never the plaintext code.
     */
    public function digest(string $code, ?int $keyVersion = null, ?string $publicCode = null): string
    {
        $keyVersion ??= (int) config('security.voucher_hmac_current_version', 1);
        $key = config("security.voucher_hmac_keys.{$keyVersion}");

        if (! is_string($key) || strlen($key) < 32) {
            throw new RuntimeException('Voucher HMAC key is missing or too short.');
        }

        $normalized = self::normalize($code);
        $message = $publicCode === null ? $normalized : strtoupper(trim($publicCode)) . "\0" . $normalized;
        return hash_hmac('sha256', $message, $key);
    }

    public function matches(string $submittedCode, string $storedDigest, int $keyVersion, ?string $publicCode = null, bool $allowLegacy = true): bool
    {
        $normalized = self::normalize($submittedCode);
        $isCurrentCode = preg_match('/^(?:[A-HJ-NP-Z2-9]{6}|\d{6}|\d{8})$/', $normalized) === 1;
        $isLegacyCode = preg_match('/^[A-HJ-NP-Z2-9]{16}$/', $normalized) === 1;
        if (! $isCurrentCode && ! $isLegacyCode) {
            return false;
        }

        if ($isCurrentCode && $publicCode !== null
            && hash_equals($storedDigest, $this->digest($normalized, $keyVersion, $publicCode))) {
            return true;
        }

        // Old trial records and test fixtures used an unbound HMAC. Continue
        // accepting those codes so the migration does not disable existing cards.
        return $allowLegacy && hash_equals($storedDigest, $this->digest($normalized, $keyVersion));
    }

    public static function normalize(string $code): string
    {
        return strtoupper(str_replace([' ', '-'], '', trim($code)));
    }
}
