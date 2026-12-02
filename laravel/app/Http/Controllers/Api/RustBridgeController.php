<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\RustServiceClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RustBridgeController extends Controller
{
    public function __construct(
        private readonly RustServiceClient $rust,
    ) {}

    public function health(): JsonResponse
    {
        $dbStatus = 'connected';
        try {
            DB::select('SELECT 1');
        } catch (\Throwable $e) {
            $dbStatus = 'error: '.$e->getMessage();
        }

        try {
            $rustHealth = $this->rust->health();
            $status = $dbStatus === 'connected' ? 200 : 503;

            return response()->json([
                'laravel' => 'ok',
                'database' => $dbStatus,
                'rust_service' => $rustHealth,
            ], $status);
        } catch (ConnectionException|RequestException $e) {
            return response()->json([
                'laravel' => 'ok',
                'database' => $dbStatus,
                'rust_service' => [
                    'status' => 'unreachable',
                    'error' => $e->getMessage(),
                ],
            ], 503);
        }
    }

    public function hash(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'payload' => ['required', 'string', 'min:1'],
            'persist' => ['sometimes', 'boolean'],
        ]);

        return $this->forwardToRust(
            fn (): array => $this->rust->hashPayload(
                $validated['payload'],
                (bool) ($validated['persist'] ?? true),
            ),
        );
    }

    public function stats(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'values' => ['required', 'array', 'min:1'],
            'values.*' => ['required', 'numeric'],
        ]);

        $values = array_map(static fn (mixed $v): float => (float) $v, $validated['values']);

        return $this->forwardToRust(fn (): array => $this->rust->computeStats($values));
    }

    public function logs(): JsonResponse
    {
        return $this->forwardToRust(fn (): array => $this->rust->listLogs());
    }

    /**
     * @param  callable(): array  $call
     */
    private function forwardToRust(callable $call): JsonResponse
    {
        try {
            return response()->json([
                'source' => 'rust-service',
                'data' => $call(),
            ]);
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
