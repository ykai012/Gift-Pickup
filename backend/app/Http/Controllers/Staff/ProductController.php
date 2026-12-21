<?php

declare(strict_types=1);

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class ProductController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => Product::query()->orderBy('name')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'sku' => ['required', 'string', 'max:48', 'unique:products,sku'],
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:10000'],
            'price_cents' => ['required', 'integer', 'min:0', 'max:100000000'],
            'validity_days' => ['nullable', 'integer', 'min:1', 'max:36500'],
            'supports_pickup' => ['required', 'boolean'],
            'supports_shipping' => ['required', 'boolean'],
        ]);

        $product = Product::query()->create(array_merge($input, ['status' => 'active']));
        return response()->json(['data' => $product], 201);
    }

    public function update(Request $request, int $productId): JsonResponse
    {
        $product = Product::query()->findOrFail($productId);
        $input = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'description' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'price_cents' => ['sometimes', 'required', 'integer', 'min:0', 'max:100000000'],
            'validity_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:36500'],
            'supports_pickup' => ['sometimes', 'required', 'boolean'],
            'supports_shipping' => ['sometimes', 'required', 'boolean'],
            'status' => ['sometimes', 'required', 'in:active,inactive'],
        ]);

        $product->fill($input)->save();
        return response()->json(['data' => $product->refresh()]);
    }
}
