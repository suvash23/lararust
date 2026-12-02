<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LogBatch;
use App\Services\RustServiceClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LogAnalyzerApiController extends Controller
{
    public function __construct(
        private readonly RustServiceClient $rust,
    ) {}

    public function batches(): JsonResponse
    {
        return response()->json(
            LogBatch::query()->latest()->paginate(20),
        );
    }

    public function analyze(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'file' => ['required', 'file', 'max:262144'],
            'store_mode' => ['sometimes', 'in:errors_only,errors_and_warnings,all'],
        ]);

        return $this->forward(fn (): array => $this->rust->analyzeLogFile(
            $validated['file'],
            $validated['store_mode'] ?? 'errors_and_warnings',
        ));
    }

    public function sample(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'lines' => ['sometimes', 'integer', 'min:100', 'max:250000'],
            'store_mode' => ['sometimes', 'in:errors_only,errors_and_warnings,all'],
        ]);

        return $this->forward(fn (): array => $this->rust->analyzeSampleLog(
            (int) ($validated['lines'] ?? 50000),
            $validated['store_mode'] ?? 'errors_and_warnings',
        ));
    }

    public function show(Request $request, LogBatch $batch): JsonResponse
    {
        $filters = $request->only(['level', 'channel', 'signature', 'q']);
        $perPage = max(1, min(200, (int) $request->query('per_page', 50)));

        $entries = $batch->entries()
            ->filter($filters)
            ->orderBy('line_number')
            ->paginate($perPage);

        return response()->json([
            'batch' => $batch,
            'entries' => $entries,
        ]);
    }

    public function destroy(LogBatch $batch): JsonResponse
    {
        $batch->delete();

        return response()->json(['deleted' => true]);
    }

    /**
     * @param  callable(): array  $call
     */
    private function forward(callable $call): JsonResponse
    {
        try {
            return response()->json($call(), 201);
        } catch (RequestException $e) {
            $status = $e->response?->status() ?? 502;

            return response()->json([
                'error' => 'rust_service_error',
                'message' => $e->response?->json('message') ?? $e->getMessage(),
            ], $status >= 400 && $status < 600 ? $status : 502);
        } catch (ConnectionException $e) {
            return response()->json([
                'error' => 'rust_service_unavailable',
                'message' => $e->getMessage(),
            ], 503);
        }
    }
}
