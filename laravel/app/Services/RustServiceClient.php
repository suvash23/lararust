<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

class RustServiceClient
{
    public function health(): array
    {
        return $this->send('get', '/health');
    }

    public function hashPayload(string $payload, bool $persist = true): array
    {
        return $this->send('post', '/api/v1/compute/hash', [
            'payload' => $payload,
            'persist' => $persist,
        ]);
    }

    /**
     * @param  list<float>  $values
     */
    public function computeStats(array $values): array
    {
        return $this->send('post', '/api/v1/compute/stats', [
            'values' => $values,
        ]);
    }

    public function listLogs(): array
    {
        return $this->send('get', '/api/v1/compute/logs');
    }

    /**
     * Stream an uploaded log file directly to the Rust analyzer without loading it into PHP memory.
     *
     * @throws RequestException
     */
    public function analyzeLogFile(
        UploadedFile $file,
        string $storeMode = 'errors_and_warnings',
        string $source = 'upload',
    ): array {
        $stream = fopen($file->getRealPath(), 'rb');
        if ($stream === false) {
            throw new \RuntimeException('Failed to open uploaded log file for streaming.');
        }

        $query = http_build_query([
            'source' => $source,
            'store_mode' => $storeMode,
            'filename' => $file->getClientOriginalName(),
        ]);

        try {
            $response = Http::baseUrl((string) config('services.rust.url'))
                ->timeout(max(60, (int) config('services.rust.timeout', 5)))
                ->acceptJson()
                ->attach('file', $stream, $file->getClientOriginalName())
                ->post("/api/v1/logs/analyze?{$query}");

            return $response->throw()->json() ?? [];
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Ask Rust to generate and benchmark-parse a synthetic multi-format log stream.
     *
     * @throws RequestException
     */
    public function analyzeSampleLog(int $lines = 50000, string $storeMode = 'errors_and_warnings'): array
    {
        $response = Http::baseUrl((string) config('services.rust.url'))
            ->timeout(max(30, (int) config('services.rust.timeout', 5)))
            ->acceptJson()
            ->asJson()
            ->post('/api/v1/logs/sample', [
                'lines' => $lines,
                'store_mode' => $storeMode,
            ]);

        return $response->throw()->json() ?? [];
    }

    /**
     * Execute a JSON HTTP request against the Rust microservice.
     *
     * @throws RequestException
     */
    private function send(string $method, string $path, array $payload = []): array
    {
        $response = match ($method) {
            'get' => $this->client()->get($path),
            'post' => $this->client()->post($path, $payload),
            default => throw new \InvalidArgumentException("Unsupported HTTP method: {$method}"),
        };

        return $response->throw()->json() ?? [];
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl((string) config('services.rust.url'))
            ->timeout((int) config('services.rust.timeout', 5))
            ->acceptJson()
            ->asJson();
    }
}
