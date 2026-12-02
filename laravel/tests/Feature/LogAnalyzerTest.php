<?php

namespace Tests\Feature;

use App\Models\LogBatch;
use App\Models\LogEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class LogAnalyzerTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_displays_batches_and_totals(): void
    {
        Http::fake([
            '*/health' => Http::response(['status' => 'ok', 'database' => 'connected'], 200),
        ]);

        LogBatch::create([
            'id' => (string) Str::uuid(),
            'filename' => 'prod-2026.log',
            'source' => 'upload',
            'status' => 'completed',
            'total_bytes' => 2_097_152,
            'total_lines' => 25_000,
            'critical_count' => 2,
            'error_count' => 18,
            'warning_count' => 40,
            'info_count' => 24_900,
            'debug_count' => 40,
            'duration_us' => 100_000,
            'top_patterns' => [],
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('prod-2026.log')
            ->assertSee('25,000')
            ->assertSee('Rust Stream Engine: Online');
    }

    public function test_uploading_log_file_streams_to_rust_and_redirects(): void
    {
        $batchId = (string) Str::uuid();

        Http::fake([
            '*/api/v1/logs/analyze*' => Http::response([
                'batch_id' => $batchId,
                'filename' => 'app.log',
                'source' => 'upload',
                'store_mode' => 'errors_and_warnings',
                'total_bytes' => 1024,
                'total_lines' => 120,
                'stored_entries' => 4,
                'critical_count' => 1,
                'error_count' => 2,
                'warning_count' => 1,
                'info_count' => 116,
                'debug_count' => 0,
                'duration_us' => 1500,
                'throughput_mb_per_sec' => 0.65,
                'lines_per_sec' => 80000,
                'top_patterns' => [],
            ], 200),
        ]);

        LogBatch::create([
            'id' => $batchId,
            'filename' => 'app.log',
            'source' => 'upload',
            'status' => 'completed',
            'total_bytes' => 1024,
            'total_lines' => 120,
            'critical_count' => 1,
            'error_count' => 2,
            'warning_count' => 1,
            'info_count' => 116,
            'debug_count' => 0,
            'duration_us' => 1500,
            'top_patterns' => [],
        ]);

        $file = UploadedFile::fake()->createWithContent(
            'app.log',
            "[2026-12-02 23:00:00] production.ERROR: Connection failed\n",
        );

        $this->post('/logs/analyze', [
            'file' => $file,
            'store_mode' => 'errors_and_warnings',
        ])->assertRedirect(route('batches.show', $batchId));
    }

    public function test_batch_detail_filters_and_exports_entries(): void
    {
        $batch = LogBatch::create([
            'id' => (string) Str::uuid(),
            'filename' => 'filtered.log',
            'source' => 'sample',
            'status' => 'completed',
            'total_bytes' => 4096,
            'total_lines' => 100,
            'critical_count' => 1,
            'error_count' => 1,
            'warning_count' => 1,
            'info_count' => 97,
            'debug_count' => 0,
            'duration_us' => 2000,
            'top_patterns' => [
                [
                    'signature' => 'Postgres timeout on shard <num>',
                    'level' => 'ERROR',
                    'count' => 1,
                    'sample_message' => 'Postgres timeout on shard 2',
                ],
            ],
        ]);

        LogEntry::create([
            'batch_id' => $batch->id,
            'line_number' => 10,
            'level' => 'ERROR',
            'channel' => 'database',
            'logged_at' => '2026-12-02 23:10:00',
            'signature' => 'Postgres timeout on shard <num>',
            'message' => 'Postgres timeout on shard 2',
            'raw_line' => '[2026-12-02 23:10:00] database.ERROR: Postgres timeout on shard 2',
        ]);

        LogEntry::create([
            'batch_id' => $batch->id,
            'line_number' => 20,
            'level' => 'WARNING',
            'channel' => 'redis',
            'logged_at' => '2026-12-02 23:10:05',
            'signature' => 'Redis latency spike <num>',
            'message' => 'Redis latency spike 140ms',
            'raw_line' => '[2026-12-02 23:10:05] redis.WARNING: Redis latency spike 140ms',
        ]);

        $this->get(route('batches.show', ['batch' => $batch, 'level' => 'ERROR', 'channel' => 'database', 'q' => 'shard']))
            ->assertOk()
            ->assertSee('Postgres timeout on shard 2')
            ->assertDontSee('Redis latency spike 140ms');

        $csv = $this->get(route('batches.export', ['batch' => $batch, 'format' => 'csv', 'level' => 'WARNING']))
            ->assertOk();

        $content = $csv->streamedContent();
        $this->assertStringContainsString('Redis latency spike 140ms', $content);
        $this->assertStringNotContainsString('Postgres timeout on shard 2', $content);
    }

    public function test_deleting_batch_cascades_entries(): void
    {
        $batch = LogBatch::create([
            'id' => (string) Str::uuid(),
            'filename' => 'delete-me.log',
            'source' => 'upload',
            'status' => 'completed',
            'total_bytes' => 512,
            'total_lines' => 10,
            'critical_count' => 0,
            'error_count' => 1,
            'warning_count' => 0,
            'info_count' => 9,
            'debug_count' => 0,
            'duration_us' => 500,
            'top_patterns' => [],
        ]);

        LogEntry::create([
            'batch_id' => $batch->id,
            'line_number' => 1,
            'level' => 'ERROR',
            'channel' => 'app',
            'logged_at' => '2026-12-02 23:15:00',
            'signature' => 'Boom',
            'message' => 'Boom',
            'raw_line' => '[2026-12-02 23:15:00] app.ERROR: Boom',
        ]);

        $this->delete(route('batches.destroy', $batch))
            ->assertRedirect(route('dashboard'));

        $this->assertDatabaseCount('log_batches', 0);
        $this->assertDatabaseCount('log_entries', 0);
    }

    public function test_api_sample_and_batch_query_endpoints(): void
    {
        $batchId = (string) Str::uuid();

        Http::fake([
            '*/api/v1/logs/sample' => Http::response([
                'batch_id' => $batchId,
                'filename' => 'sample-1000-lines.log',
                'source' => 'sample',
                'total_lines' => 1000,
            ], 200),
        ]);

        $this->postJson('/api/logs/sample', ['lines' => 1000])
            ->assertCreated()
            ->assertJsonPath('batch_id', $batchId);

        LogBatch::create([
            'id' => $batchId,
            'filename' => 'sample-1000-lines.log',
            'source' => 'sample',
            'status' => 'completed',
            'total_bytes' => 80_000,
            'total_lines' => 1000,
            'critical_count' => 10,
            'error_count' => 30,
            'warning_count' => 50,
            'info_count' => 760,
            'debug_count' => 150,
            'duration_us' => 1200,
            'top_patterns' => [],
        ]);

        $this->getJson('/api/logs/batches')
            ->assertOk()
            ->assertJsonPath('data.0.filename', 'sample-1000-lines.log');

        $this->getJson("/api/logs/batches/{$batchId}")
            ->assertOk()
            ->assertJsonPath('batch.total_lines', 1000);
    }
}
