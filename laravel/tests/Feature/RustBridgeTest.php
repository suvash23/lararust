<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RustBridgeTest extends TestCase
{
    public function test_health_endpoint_aggregates_laravel_db_and_rust(): void
    {
        Http::fake([
            '*/health' => Http::response([
                'status' => 'ok',
                'service' => 'lararust-service',
                'database' => 'connected',
            ], 200),
        ]);

        $response = $this->getJson('/api/health');

        $response->assertOk()
            ->assertJson([
                'laravel' => 'ok',
                'database' => 'connected',
                'rust_service' => [
                    'status' => 'ok',
                    'service' => 'lararust-service',
                ],
            ]);
    }

    public function test_hash_endpoint_validates_and_forwards_to_rust(): void
    {
        Http::fake([
            '*/api/v1/compute/hash' => Http::response([
                'id' => '00000000-0000-0000-0000-000000000001',
                'algorithm' => 'sha256',
                'digest' => 'abc123',
                'input_bytes' => 5,
                'duration_us' => 12,
                'persisted' => true,
            ], 200),
        ]);

        $response = $this->postJson('/api/compute/hash', [
            'payload' => 'hello',
            'persist' => true,
        ]);

        $response->assertOk()
            ->assertJsonPath('source', 'rust-service')
            ->assertJsonPath('data.algorithm', 'sha256')
            ->assertJsonPath('data.digest', 'abc123');
    }

    public function test_stats_endpoint_validates_numeric_array(): void
    {
        $this->postJson('/api/compute/stats', ['values' => []])
            ->assertUnprocessable();

        Http::fake([
            '*/api/v1/compute/stats' => Http::response([
                'count' => 3,
                'sum' => 6.0,
                'mean' => 2.0,
                'min' => 1.0,
                'max' => 3.0,
                'median' => 2.0,
                'std_dev' => 0.81649658,
                'duration_us' => 5,
            ], 200),
        ]);

        $this->postJson('/api/compute/stats', ['values' => [1, 2, 3]])
            ->assertOk()
            ->assertJsonPath('data.mean', 2);
    }
}
