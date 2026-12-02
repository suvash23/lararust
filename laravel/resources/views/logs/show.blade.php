@extends('layouts.app')

@section('title', $batch->filename.' — LaraRust Log Analyzer')

@section('topbar_right')
    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
        <a href="{{ route('dashboard') }}" class="btn btn-secondary btn-sm">← Back to Dashboard</a>
        <a href="{{ route('batches.export', array_merge(['batch' => $batch, 'format' => 'csv'], $filters)) }}" class="btn btn-secondary btn-sm">Export CSV</a>
        <a href="{{ route('batches.export', array_merge(['batch' => $batch, 'format' => 'json'], $filters)) }}" class="btn btn-secondary btn-sm">Export JSON</a>
        <form action="{{ route('batches.destroy', $batch) }}" method="POST" onsubmit="return confirm('Delete this batch?');">
            @csrf
            @method('DELETE')
            <button type="submit" class="btn btn-danger btn-sm">Delete Batch</button>
        </form>
    </div>
@endsection

@section('content')
    <div class="card" style="margin-bottom: 18px;">
        <div style="display: flex; flex-wrap: wrap; justify-content: space-between; gap: 12px; align-items: center;">
            <div>
                <h2 style="margin-bottom: 2px;">{{ $batch->filename }}</h2>
                <div class="mono" style="color: var(--muted);">Batch {{ $batch->id }} · Source: {{ $batch->source }} · {{ $batch->created_at?->toDateTimeString() }}</div>
            </div>
            <div>
                <span class="badge badge-CRITICAL">CRIT {{ number_format($batch->critical_count) }}</span>
                <span class="badge badge-ERROR">ERR {{ number_format($batch->error_count) }}</span>
                <span class="badge badge-WARNING">WARN {{ number_format($batch->warning_count) }}</span>
                <span class="badge badge-INFO">INFO {{ number_format($batch->info_count) }}</span>
                <span class="badge badge-DEBUG">DEBUG {{ number_format($batch->debug_count) }}</span>
            </div>
        </div>
    </div>

    <div class="grid grid-4" style="margin-bottom: 20px;">
        <div class="card">
            <div class="kpi-label">Total Lines Scanned</div>
            <div class="kpi-value">{{ number_format($batch->total_lines) }}</div>
            <div class="kpi-sub">{{ $batch->humanSize() }}</div>
        </div>
        <div class="card">
            <div class="kpi-label">Rust Parse Duration</div>
            <div class="kpi-value">{{ number_format($batch->durationMs(), 2) }} <span style="font-size: 14px;">ms</span></div>
            <div class="kpi-sub">{{ number_format($batch->duration_us) }} µs</div>
        </div>
        <div class="card">
            <div class="kpi-label">Throughput</div>
            <div class="kpi-value" style="color: var(--accent-2);">{{ number_format($batch->throughputMbPerSec(), 2) }} <span style="font-size: 14px;">MB/s</span></div>
            <div class="kpi-sub">{{ number_format($batch->linesPerSec()) }} lines/sec</div>
        </div>
        <div class="card">
            <div class="kpi-label">Matching Stored Entries</div>
            <div class="kpi-value">{{ number_format($entries->total()) }}</div>
            <div class="kpi-sub">Filtered in PostgreSQL</div>
        </div>
    </div>

    @if (!empty($batch->top_patterns))
        <section class="card" style="margin-bottom: 20px;">
            <h2>Top Detected Error &amp; Warning Signatures</h2>
            <p class="sub">Normalized by Rust in-stream (IDs, numbers, IPs, and quoted strings collapsed). Click a signature to filter.</p>
            <div class="table-wrap">
                <table>
                    <thead>
                    <tr>
                        <th>Count</th>
                        <th>Level</th>
                        <th>Signature</th>
                        <th>Sample Message</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($batch->top_patterns as $pattern)
                        <tr>
                            <td class="mono" style="font-weight: 700;">{{ number_format((int) ($pattern['count'] ?? 0)) }}</td>
                            <td><span class="badge badge-{{ $pattern['level'] ?? 'ERROR' }}">{{ $pattern['level'] ?? 'ERROR' }}</span></td>
                            <td class="mono">
                                <a href="{{ route('batches.show', array_merge(['batch' => $batch], array_filter(['level' => $filters['level'] ?? null, 'channel' => $filters['channel'] ?? null, 'q' => $filters['q'] ?? null, 'signature' => $pattern['signature'] ?? '']))) }}">
                                    {{ $pattern['signature'] ?? '' }}
                                </a>
                            </td>
                            <td style="color: var(--muted); font-size: 12px;">{{ $pattern['sample_message'] ?? '' }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <section class="card" style="margin-bottom: 20px;">
        <h2>Filter Stored Entries</h2>
        <form method="GET" action="{{ route('batches.show', $batch) }}" class="form-row">
            <div style="min-width: 140px;">
                <label for="filter-level">Level</label>
                <select id="filter-level" name="level">
                    @foreach (['ALL', 'CRITICAL', 'ERROR', 'WARNING', 'INFO', 'DEBUG'] as $lvl)
                        <option value="{{ $lvl }}" @selected(($filters['level'] ?? 'ALL') === $lvl)>{{ $lvl }}</option>
                    @endforeach
                </select>
            </div>
            <div style="min-width: 150px;">
                <label for="filter-channel">Channel</label>
                <select id="filter-channel" name="channel">
                    <option value="ALL">All channels</option>
                    @foreach ($channels as $ch)
                        <option value="{{ $ch }}" @selected(($filters['channel'] ?? '') === $ch)>{{ $ch }}</option>
                    @endforeach
                </select>
            </div>
            <div style="flex: 1; min-width: 200px;">
                <label for="filter-signature">Signature (exact)</label>
                <input id="filter-signature" type="text" name="signature" value="{{ $filters['signature'] ?? '' }}" placeholder="e.g. Connection refused ...">
            </div>
            <div style="flex: 1; min-width: 200px;">
                <label for="filter-q">Search message / raw line</label>
                <input id="filter-q" type="text" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Keyword, IP, job name...">
            </div>
            <div style="display: flex; gap: 8px;">
                <button type="submit" class="btn btn-primary">Apply Filters</button>
                <a href="{{ route('batches.show', $batch) }}" class="btn btn-secondary">Reset</a>
            </div>
        </form>
    </section>

    <section class="card">
        <h2>Log Entries ({{ number_format($entries->total()) }})</h2>
        @if ($entries->isEmpty())
            <p style="color: var(--muted); margin: 12px 0;">No stored log entries match the current filters.</p>
        @else
            <div class="table-wrap">
                <table>
                    <thead>
                    <tr>
                        <th>Line</th>
                        <th>Level</th>
                        <th>Channel</th>
                        <th>Timestamp</th>
                        <th>Message &amp; Raw Line</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($entries as $entry)
                        <tr>
                            <td class="mono" style="color: var(--muted);">#{{ number_format($entry->line_number) }}</td>
                            <td><span class="badge badge-{{ $entry->level }}">{{ $entry->level }}</span></td>
                            <td class="mono">{{ $entry->channel ?? '—' }}</td>
                            <td class="mono" style="white-space: nowrap; color: var(--muted);">{{ $entry->logged_at ?? '—' }}</td>
                            <td>
                                <div>{{ $entry->message }}</div>
                                <details>
                                    <summary>Raw line &amp; signature</summary>
                                    <div class="mono" style="color: var(--accent-2); margin-top: 6px;">Signature: {{ $entry->signature }}</div>
                                    <pre class="mono">{{ $entry->raw_line }}</pre>
                                </details>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>

            <div class="pagination">
                {{ $entries->links() }}
            </div>
        @endif
    </section>
@endsection
