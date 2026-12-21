<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use App\Models\Store;
use Symfony\Component\HttpFoundation\Response;

final class RequireStaffRole
{
    /** @param list<string> $roles */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $staff = $request->user();
        if (! $staff || $staff->status !== 'active' || ! in_array($staff->role, $roles, true)) {
            return response()->json(['message' => '无权执行此操作。'], 403);
        }
        if ($staff->store_id !== null
            && ! Store::query()->whereKey($staff->store_id)->where('status', 'active')->exists()) {
            return response()->json(['message' => '所属门店已停用，请联系管理员。'], 403);
        }

        return $next($request);
    }
}
