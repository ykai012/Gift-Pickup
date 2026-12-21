<?php

declare(strict_types=1);

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\Staff;
use App\Services\StaffManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StaffController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => Staff::query()->orderBy('id')->get([
            'id', 'name', 'username', 'role', 'store_id', 'status', 'last_login_at', 'permission_overrides', 'permission_version',
        ])])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, StaffManagementService $management): JsonResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'username' => ['required', 'string', 'regex:/^[a-z0-9._-]{3,80}$/', 'unique:staff,username'],
            'password' => ['required', ...$this->passwordRules()],
            'role' => ['required', 'in:admin,operations,store_manager,clerk'],
            'store_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $staff = $management->create($request->user(), $input);
        return response()->json(['data' => $staff->only(['id', 'name', 'username', 'role', 'store_id', 'status'])], 201)
            ->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, int $staffId, StaffManagementService $management): JsonResponse
    {
        $input = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'status' => ['sometimes', 'required', 'in:active,inactive'],
            'password' => ['sometimes', 'required', ...$this->passwordRules()],
            'role' => ['sometimes', 'required', 'in:admin,operations,store_manager,clerk'],
            'store_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'username' => ['prohibited'],
        ]);
        $staff = $management->update($request->user(), $staffId, $input);
        return response()->json(['data' => $staff->only(['id', 'name', 'username', 'role', 'store_id', 'status'])])
            ->header('Cache-Control', 'no-store');
    }

    private function passwordRules(): array
    {
        return ['string', 'min:14', static function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_string($value) && strlen($value) > 72) {
                $fail('密码不能超过 72 字节。');
            }
        }];
    }
}
