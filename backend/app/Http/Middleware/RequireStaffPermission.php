<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Staff;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireStaffPermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $staff = $request->user();
        abort_unless($staff instanceof Staff && $permissions !== [], 403, '无权执行此操作。');
        foreach ($permissions as $permission) {
            abort_unless($staff->hasPermission($permission), 403, '缺少此操作权限，请联系管理员。');
        }
        return $next($request);
    }
}
