<?php

declare(strict_types=1);

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\Staff;
use App\Models\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

final class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $input = $request->validate([
            'username' => ['required', 'string', 'max:80'],
            'password' => ['required', 'string', 'max:200'],
            'device_name' => ['required', 'string', 'max:80'],
        ]);

        $throttleKey = Str::lower($input['username']) . '|' . $request->ip();
        if (RateLimiter::tooManyAttempts('staff-login:' . hash('sha256', $throttleKey), 5)) {
            return response()->json(['message' => '登录尝试过多，请稍后再试。'], 429);
        }

        $staff = Staff::query()->where('username', $input['username'])->first();
        $storeIsActive = ! $staff || $staff->store_id === null
            || Store::query()->whereKey($staff->store_id)->where('status', 'active')->exists();
        if (! $staff || $staff->status !== 'active' || ! $storeIsActive || ! Hash::check($input['password'], $staff->password)) {
            RateLimiter::hit('staff-login:' . hash('sha256', $throttleKey), 900);
            return response()->json(['message' => '账号或密码错误。'], 422);
        }

        RateLimiter::clear('staff-login:' . hash('sha256', $throttleKey));

        $staff->forceFill(['last_login_at' => now()])->save();
        $token = $staff->createToken($input['device_name'], ['staff'])->plainTextToken;

        return response()->json([
            'data' => [
                'token' => $token,
                'staff' => [
                    'id' => $staff->id,
                    'name' => $staff->name,
                    'username' => $staff->username,
                    'role' => $staff->role,
                    'store_id' => $staff->store_id,
                    'permissions' => $staff->permissions(),
                ],
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function me(Request $request): JsonResponse
    {
        $staff = $request->user();
        return response()->json(['data' => [
            'id' => $staff->id,
            'name' => $staff->name,
            'username' => $staff->username,
            'role' => $staff->role,
            'store_id' => $staff->store_id,
            'permissions' => $staff->permissions(),
        ]])->header('Cache-Control', 'no-store, private');
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();
        return response()->json(['message' => '已退出登录。']);
    }
}
