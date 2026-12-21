<?php

declare(strict_types=1);

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Services\StaffPermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PermissionController extends Controller
{
    public function index(StaffPermissionService $permissions): JsonResponse
    {
        return response()->json(['data' => $permissions->matrix()])->header('Cache-Control', 'no-store, private');
    }

    public function updateRole(Request $request, string $role, StaffPermissionService $permissions): JsonResponse
    {
        $input = $request->validate([
            'permissions' => ['present', 'array', 'max:100'],
            'permissions.*' => ['required', 'string', 'distinct', 'max:80'],
            'version' => ['required', 'integer', 'min:0'], 'reason' => ['required', 'string', 'min:4', 'max:200'],
        ]);
        abort_unless(array_is_list($input['permissions']), 422, '权限必须为列表。');
        return response()->json(['data' => $permissions->updateRole($request->user(), $role, $input['permissions'], (int) $input['version'], $input['reason'])])
            ->header('Cache-Control', 'no-store, private');
    }

    public function updateStaff(Request $request, int $staffId, StaffPermissionService $permissions): JsonResponse
    {
        $input = $request->validate([
            'overrides' => ['present', 'array', 'max:100'], 'version' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'min:4', 'max:200'],
        ]);
        $staff = $permissions->updateStaff($request->user(), $staffId, $input['overrides'], (int) $input['version'], $input['reason']);
        return response()->json(['data' => [...$staff->only(['id', 'permission_overrides', 'permission_version']),
            'permissions' => $permissions->effective($staff)]])->header('Cache-Control', 'no-store, private');
    }
}
