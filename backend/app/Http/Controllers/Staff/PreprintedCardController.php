<?php

declare(strict_types=1);

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\PreprintedCard;
use App\Services\PreprintedCardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final class PreprintedCardController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'suffix' => ['nullable', 'regex:/^\d{8}$/'],
            'status' => ['nullable', 'in:awaiting_receipt,stocked,assigned,voided'],
        ]);
        $staff = $request->user();
        $query = PreprintedCard::query();
        if (! $staff->canManageAllStores()) $query->where('store_id', $staff->store_id);
        if (! empty($input['suffix'])) $query->where('suffix', $input['suffix']);
        if (! empty($input['status'])) $query->where('status', $input['status']);
        return response()->json(['data' => $query->orderByDesc('id')->paginate(30)])
            ->header('Cache-Control', 'no-store, private');
    }

    public function batches(): JsonResponse
    {
        $batches = DB::table('preprinted_card_batches')->orderByDesc('id')->limit(30)->get();
        foreach ($batches as $batch) {
            unset($batch->request_key);
            $batch->counts = PreprintedCard::query()->where('batch_id', $batch->id)
                ->selectRaw('status, COUNT(*) AS quantity')->groupBy('status')->get();
        }
        return response()->json(['data' => $batches])->header('Cache-Control', 'no-store, private');
    }

    public function generate(Request $request, PreprintedCardService $cards): Response
    {
        $input = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:5000'],
            'request_key' => ['required', 'string', 'regex:/^[A-Za-z0-9._:-]{16,80}$/'],
        ]);
        try {
            $batch = $cards->generate((int) $input['quantity'], $input['request_key'], $request->user());
            $stream = fopen('php://temp', 'w+');
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, ['batch_no', 'suffix', 'secret_code'], ',', '"', '');
            foreach ($batch['rows'] as $row) fputcsv($stream, array_values($row), ',', '"', '');
            rewind($stream);
            $csv = stream_get_contents($stream);
            fclose($stream);
            return response($csv, 201, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="' . $batch['batch_no'] . '.csv"',
                'Cache-Control' => 'no-store, private, max-age=0', 'Pragma' => 'no-cache',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422)->header('Cache-Control', 'no-store');
        }
    }

    public function receive(Request $request, PreprintedCardService $cards): JsonResponse
    {
        $input = $request->validate([
            'suffix' => ['required', 'string', 'regex:/^\d{8}$/'],
            'store_id' => ['required', 'integer', 'min:1'],
            'batch_id' => ['nullable', 'integer', 'min:1'],
        ]);
        try {
            $card = $cards->receive($input['suffix'], (int) $input['store_id'], $request->user(), isset($input['batch_id']) ? (int) $input['batch_id'] : null);
            return response()->json(['data' => $card])
                ->header('Cache-Control', 'no-store, private');
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422)->header('Cache-Control', 'no-store');
        }
    }

    public function receiveBatch(Request $request, PreprintedCardService $cards): JsonResponse
    {
        $input = $request->validate([
            'batch_id' => ['required', 'integer', 'min:1'],
            'store_id' => ['required', 'integer', 'min:1'],
            'suffixes' => ['required', 'array', 'min:1', 'max:5000'],
            'suffixes.*' => ['required', 'string', 'regex:/^\d{8}$/'],
            'commit' => ['sometimes', 'boolean'],
        ]);
        try {
            return response()->json(['data' => $cards->receiveManifest(
                $input['suffixes'], (int) $input['batch_id'], (int) $input['store_id'], $request->user(), (bool) ($input['commit'] ?? false),
            )])->header('Cache-Control', 'no-store, private');
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422)->header('Cache-Control', 'no-store');
        }
    }

    public function retireBatch(Request $request, int $batchId, PreprintedCardService $cards): JsonResponse
    {
        $input = $request->validate(['reason' => ['required', 'string', 'min:4', 'max:240']]);
        return response()->json(['data' => $cards->retireBatch($batchId, $request->user(), $input['reason'])])
            ->header('Cache-Control', 'no-store, private');
    }

    public function retire(Request $request, PreprintedCardService $cards): JsonResponse
    {
        $input = $request->validate([
            'suffix' => ['required', 'string', 'regex:/^\d{8}$/'], 'reason' => ['required', 'string', 'min:4', 'max:240'],
            'sample_secret' => ['nullable', 'string', 'regex:/^\d{8}$/'],
        ]);
        try {
            return response()->json(['data' => $cards->retire($input['suffix'], $request->user(), $input['reason'], $input['sample_secret'] ?? null)])
                ->header('Cache-Control', 'no-store, private');
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422)->header('Cache-Control', 'no-store');
        }
    }
}
