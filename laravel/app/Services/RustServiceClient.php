<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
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
