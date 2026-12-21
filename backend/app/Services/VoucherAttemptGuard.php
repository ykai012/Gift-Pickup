<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\VoucherAttemptLocked;
use App\Models\GiftVoucher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Persistent per-voucher lockout shared by all client IP addresses. */
final class VoucherAttemptGuard
{
    private const MAX_FAILURES = 5;
    private const LOCK_MINUTES = 30;

    public function assertAllowed(GiftVoucher $voucher): void
    {
        $attempt = DB::table('voucher_verification_attempts')
            ->where('voucher_id', $voucher->id)
            ->first();

        if (! $attempt || ! $attempt->locked_until) return;

        $lockedUntil = Carbon::parse($attempt->locked_until);
        if ($lockedUntil->isFuture()) {
            throw new VoucherAttemptLocked(max(1, (int) ceil(now()->diffInSeconds($lockedUntil))));
        }

        DB::table('voucher_verification_attempts')->where('voucher_id', $voucher->id)->update([
            'failed_attempts' => 0,
            'locked_until' => null,
            'last_failed_at' => null,
            'updated_at' => now(),
        ]);
    }

    public function registerFailure(GiftVoucher $voucher): void
    {
        DB::transaction(function () use ($voucher): void {
            DB::table('voucher_verification_attempts')->insertOrIgnore([
                'voucher_id' => $voucher->id,
                'failed_attempts' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $attempt = DB::table('voucher_verification_attempts')
                ->where('voucher_id', $voucher->id)
                ->lockForUpdate()
                ->first();
            if (! $attempt) return;

            if ($attempt->locked_until && Carbon::parse($attempt->locked_until)->isPast()) {
                $attempt->failed_attempts = 0;
            }

            $failures = min(self::MAX_FAILURES, (int) $attempt->failed_attempts + 1);
            DB::table('voucher_verification_attempts')->where('voucher_id', $voucher->id)->update([
                'failed_attempts' => $failures,
                'locked_until' => $failures >= self::MAX_FAILURES ? now()->addMinutes(self::LOCK_MINUTES) : null,
                'last_failed_at' => now(),
                'updated_at' => now(),
            ]);
        }, attempts: 3);
    }

    public function clear(GiftVoucher $voucher): void
    {
        DB::table('voucher_verification_attempts')->where('voucher_id', $voucher->id)->delete();
    }
}
