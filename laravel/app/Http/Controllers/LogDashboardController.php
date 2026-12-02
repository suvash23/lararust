<?php

namespace App\Http\Controllers;

use App\Models\LogBatch;
use App\Services\RustServiceClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LogDashboardController extends Controller
{
    public function __construct(
        private readonly RustServiceClient $rust,
    ) {}

    public function index(): View
    {
        $batches = LogBatch::query()->latest()->paginate(10);

        $totals = LogBatch::query()
            ->selectRaw('COUNT(*) as batch_count')
            ->selectRaw('COALESCE(SUM(total_lines), 0) as total_lines')
            ->selectRaw('COALESCE(SUM(critical_count + error_count), 0) as total_errors')
            ->selectRaw('COALESCE(SUM(warning_count), 0) as total_warnings')
            ->selectRaw('COALESCE(SUM(total_bytes), 0) as total_bytes')
            ->selectRaw('COALESCE(SUM(duration_us), 0) as total_duration_us')
            ->first();

        $totalDurationSec = ($totals?->total_duration_us ?? 0) / 1_000_000;
        $avgThroughput = $totalDurationSec > 0
            ? round((($totals->total_bytes ?? 0) / (1024 * 1024)) / $totalDurationSec, 2)
            : 0.0;

        $rustHealth = $this->checkRustHealth();

        return view('logs.index', [
            'batches' => $batches,
            'totals' => $totals,
            'avgThroughput' => $avgThroughput,
            'rustHealth' => $rustHealth,
        ]);
    }

    public function analyze(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'file' => ['required', 'file', 'max:262144'],
            'store_mode' => ['sometimes', 'in:errors_only,errors_and_warnings,all'],
        ]);

        try {
            $result = $this->rust->analyzeLogFile(
                $validated['file'],
                $validated['store_mode'] ?? 'errors_and_warnings',
            );

            return redirect()
                ->route('batches.show', $result['batch_id'])
                ->with('status', sprintf(
                    'Analyzed %s lines in %.2f ms (%.2f MB/s) — detected %d critical/error and %d warning entries.',
                    number_format((int) $result['total_lines']),
                    ((int) $result['duration_us']) / 1000,
                    (float) $result['throughput_mb_per_sec'],
                    (int) $result['critical_count'] + (int) $result['error_count'],
                    (int) $result['warning_count'],
                ));
        } catch (\Throwable $e) {
            return back()->withErrors(['rust' => 'Rust analyzer failed: '.$e->getMessage()]);
        }
    }

    public function sample(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'lines' => ['sometimes', 'integer', 'min:100', 'max:250000'],
            'store_mode' => ['sometimes', 'in:errors_only,errors_and_warnings,all'],
        ]);

        try {
            $result = $this->rust->analyzeSampleLog(
                (int) ($validated['lines'] ?? 50000),
                $validated['store_mode'] ?? 'errors_and_warnings',
            );

            return redirect()
                ->route('batches.show', $result['batch_id'])
                ->with('status', sprintf(
                    'Benchmark complete: %s lines parsed in %.2f ms (%.2f MB/s, %s lines/sec).',
                    number_format((int) $result['total_lines']),
                    ((int) $result['duration_us']) / 1000,
                    (float) $result['throughput_mb_per_sec'],
                    number_format((int) $result['lines_per_sec']),
                ));
        } catch (\Throwable $e) {
            return back()->withErrors(['rust' => 'Rust benchmark failed: '.$e->getMessage()]);
        }
    }

    public function show(Request $request, LogBatch $batch): View
    {
        $filters = $request->only(['level', 'channel', 'signature', 'q']);

        $entries = $batch->entries()
            ->filter($filters)
            ->orderBy('line_number')
            ->paginate(50)
            ->withQueryString();

        $channels = $batch->entries()
            ->whereNotNull('channel')
            ->distinct()
            ->orderBy('channel')
            ->pluck('channel');

        return view('logs.show', [
            'batch' => $batch,
            'entries' => $entries,
            'channels' => $channels,
            'filters' => $filters,
        ]);
    }

    public function export(Request $request, LogBatch $batch): StreamedResponse
    {
        $filters = $request->only(['level', 'channel', 'signature', 'q']);
        $format = $request->query('format', 'csv') === 'json' ? 'json' : 'csv';
        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $batch->filename) ?: 'logs';

        $query = $batch->entries()->filter($filters)->orderBy('line_number');

        if ($format === 'json') {
            return response()->streamDownload(function () use ($query): void {
                echo "[\n";
                $first = true;
                foreach ($query->cursor() as $entry) {
                    if (! $first) {
                        echo ",\n";
                    }
                    $first = false;
                    echo json_encode([
                        'line_number' => $entry->line_number,
                        'level' => $entry->level,
                        'channel' => $entry->channel,
                        'logged_at' => $entry->logged_at,
                        'signature' => $entry->signature,
                        'message' => $entry->message,
                    ], JSON_UNESCAPED_SLASHES);
                }
                echo "\n]\n";
            }, "{$safeName}-filtered.json", ['Content-Type' => 'application/json']);
        }

        return response()->streamDownload(function () use ($query): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['line_number', 'level', 'channel', 'logged_at', 'signature', 'message']);
            foreach ($query->cursor() as $entry) {
                fputcsv($out, [
                    $entry->line_number,
                    $entry->level,
                    $entry->channel,
                    $entry->logged_at,
                    $entry->signature,
                    $entry->message,
                ]);
            }
            fclose($out);
        }, "{$safeName}-filtered.csv", ['Content-Type' => 'text/csv']);
    }

    public function destroy(LogBatch $batch): RedirectResponse
    {
        $filename = $batch->filename;
        $batch->delete();

        return redirect()
            ->route('dashboard')
            ->with('status', "Deleted log batch \"{$filename}\" and all its entries.");
    }

    private function checkRustHealth(): array
    {
        $dbOk = true;
        try {
            DB::select('SELECT 1');
        } catch (\Throwable) {
            $dbOk = false;
        }

        try {
            $health = $this->rust->health();

            return [
                'online' => ($health['status'] ?? '') === 'ok',
                'database' => $dbOk ? 'connected' : 'error',
                'detail' => $health,
            ];
        } catch (\Throwable $e) {
            return [
                'online' => false,
                'database' => $dbOk ? 'connected' : 'error',
                'error' => $e->getMessage(),
            ];
        }
    }
}
