<?php

declare(strict_types=1);

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Services\IntegrationConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class IntegrationConfigController extends Controller
{
    public function index(IntegrationConfigService $configs): JsonResponse
    {
        return response()->json(['data' => $configs->all()])->header('Cache-Control', 'no-store, private');
    }

    public function update(Request $request, string $integrationKey, IntegrationConfigService $configs): JsonResponse
    {
        $input = $request->validate([
            'provider' => ['required', 'string', 'max:40'],
            'enabled' => ['required', 'boolean'],
            'values' => ['present', 'array', 'max:30'],
            'values.*' => ['nullable', 'string', 'max:20000'],
            'clear_secrets' => ['present', 'array', 'max:20'],
            'clear_secrets.*' => ['string', 'max:80'],
        ]);
        // Laravel normalizes blank input strings to null; blank secret inputs
        // must preserve the existing value, and blank ordinary fields clear it.
        $input['values'] = array_map(static fn ($value) => $value ?? '', $input['values']);
        $result = $configs->update($integrationKey, $input, $request->user());
        return response()->json(['data' => $result])
            ->header('Cache-Control', 'no-store, private, max-age=0')
            ->header('Pragma', 'no-cache');
    }
}
