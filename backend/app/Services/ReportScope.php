<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

final class ReportScope
{
    public function resolve(Request $request): array
    {
        $input = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d'],
            'store_id' => ['nullable', 'integer', 'min:1', 'exists:stores,id'],
        ]);
        $from = Carbon::createFromFormat('Y-m-d', $input['from'])->startOfDay();
        $to = Carbon::createFromFormat('Y-m-d', $input['to'])->startOfDay();
        if ($to->lt($from) || $from->diffInDays($to) > 31) {
            throw ValidationException::withMessages(['to' => '日期范围最多 32 天且结束日期不能早于开始日期。']);
        }
        $staff = $request->user();
        $storeId = $staff->canManageAllStores() ? ($input['store_id'] ?? null) : (int) ($staff->store_id ?? 0);
        return [$from, $to, $to->copy()->addDay(), $storeId === null ? null : (int) $storeId];
    }
}
