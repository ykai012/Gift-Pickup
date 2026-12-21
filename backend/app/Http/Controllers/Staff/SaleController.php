<?php

declare(strict_types=1);

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\Staff;
use App\Services\ManualSaleService;
use App\Services\SalesPolicyService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

final class SaleController extends Controller
{
    public function settings(Request $request, SalesPolicyService $policy): JsonResponse
    {
        return response()->json(['data' => $policy->current()])->header('Cache-Control', 'no-store, private');
    }

    public function updateSettings(Request $request, SalesPolicyService $policy): JsonResponse
    {
        $input = $request->validate(['receipt_required' => ['required', 'boolean']]);
        try {
            return response()->json(['data' => $policy->update((bool) $input['receipt_required'], $request->user())])
                ->header('Cache-Control', 'no-store, private');
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function store(Request $request, ManualSaleService $sales): JsonResponse
    {
        /** @var Staff $staff */
        $staff = $request->user();
        $input = $request->validate([
            'store_id' => ['required', 'integer', 'min:1'],
            'payment_method' => ['required', 'in:cash,wechat_offline,alipay_offline,bank_card,other'],
            'receipt_no' => ['nullable', 'string', 'max:80'],
            'paid_amount_cents' => ['nullable', 'integer', 'min:0'],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.product_id' => ['required', 'integer', 'min:1'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:200'],
        ]);

        if (! $staff->canManageAllStores() && (int) $staff->store_id !== (int) $input['store_id']) {
            return response()->json(['message' => '无权在其他门店登记销售。'], 403);
        }
        if (! $staff->hasPermission('sales.discount') && array_key_exists('paid_amount_cents', $input)) {
            return response()->json(['message' => '无权为销售设置实收金额或折扣。'], 403);
        }

        try {
            $sale = $sales->recordPaidSale(
                (int) $input['store_id'],
                (int) $staff->id,
                $input['payment_method'],
                $input['lines'],
                $input['receipt_no'] ?? null,
                $input['paid_amount_cents'] ?? null,
            );

            return response()->json(['data' => [
                'sale_id' => $sale->id,
                'sale_no' => $sale->sale_no,
                'status' => $sale->status,
                'paid_amount_cents' => $sale->paid_amount_cents,
                'items' => $sale->items->map(static fn ($item): array => [
                    'product_name' => $item->product_name_snapshot,
                    'quantity' => $item->quantity,
                ]),
                'next_step' => '请在销售记录中为这份礼品生成一张礼品卡，并通过本机打印桥接打印。',
            ]], 201);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function reverse(Request $request, int $saleId, ManualSaleService $sales): JsonResponse
    {
        /** @var Staff $staff */
        $staff = $request->user();
        $input = $request->validate([
            'reason' => ['required', 'string', 'min:4', 'max:240'],
        ]);
        try {
            $sales->reverse($saleId, $staff, trim($input['reason']));
            return response()->json(['data' => ['status' => 'cancelled']])->header('Cache-Control', 'no-store, private');
        } catch (AuthorizationException $exception) {
            return response()->json(['message' => $exception->getMessage()], 403)
                ->header('Cache-Control', 'no-store, private');
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422)
                ->header('Cache-Control', 'no-store, private');
        }
    }
}
