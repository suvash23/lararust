@extends('layouts.app')

@section('title', 'Dashboard — LaraRust Log Analyzer')

@section('topbar_right')
    <div class="status-pill">
        <span class="dot {{ $rustHealth['online'] ? 'dot-ok' : 'dot-bad' }}"></span>
        <span>Rust Stream Engine: {{ $rustHealth['online'] ? 'Online' : 'Offline' }}</span>
        <span style="color: var(--muted);">| DB: {{ $rustHealth['database'] }}</span>
    </div>
@endsection

@section('content')
    <div class="grid grid-4" style="margin-bottom: 20px;">
        <div class="card">
            <div class="kpi-label">Analyzed Batches</div>
            <div class="kpi-value">{{ number_format((int) ($totals->batch_count ?? 0)) }}</div>
            <div class="kpi-sub">Stored in PostgreSQL</div>
        </div>
        <div class="card">
            <div class="kpi-label">Lines Streamed</div>
            <div class="kpi-value">{{ number_format((int) ($totals->total_lines ?? 0)) }}</div>
            <div class="kpi-sub">O(1) buffered Rust reader</div>
        </div>
        <div class="card">
            <div class="kpi-label">Errors &amp; Criticals</div>
            <div class="kpi-value" style="color: var(--err);">{{ number_format((int) ($totals->total_errors ?? 0)) }}</div>
            <div class="kpi-sub">{{ number_format((int) ($totals->total_warnings ?? 0)) }} warnings detected</div>
        </div>
        <div class="card">
            <div class="kpi-label">Avg Rust Throughput</div>
            <div class="kpi-value" style="color: var(--accent-2);">{{ number_format($avgThroughput, 2) }} <span style="font-size: 14px;">MB/s</span></div>
            <div class="kpi-sub">Parse + pattern grouping + UNNEST insert</div>
        </div>
    </div>

    <div class="grid grid-2" style="margin-bottom: 24px;">
        <section class="card">
            <h2>Stream &amp; Analyze Log File</h2>
            <p class="sub">Laravel streams the file handle directly to Rust (`multipart` -> `BufReader`), avoiding PHP memory spikes.</p>
            <form action="{{ route('logs.analyze') }}" method="POST" enctype="multipart/form-data">
                @csrf
                <div style="margin-bottom: 12px;">
                    <label for="log-file">Log file (.log, .txt, up to 256 MB)</label>
                    <input id="log-file" type="file" name="file" accept=".log,.txt,text/plain" required>
                </div>
                <div class="form-row">
                    <div style="flex: 1; min-width: 180px;">
                        <label for="upload-store-mode">Persist entries in PostgreSQL</label>
                        <select id="upload-store-mode" name="store_mode">
                            <option value="errors_and_warnings" selected>Errors, Criticals &amp; Warnings (Recommended)</option>
                            <option value="errors_only">Errors &amp; Criticals Only</option>
                            <option value="all">All Levels (capped at 25,000 rows)</option>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-primary">Upload &amp; Parse with Rust</button>
                </div>
            </form>
        </section>

        <section class="card">
            <h2>Benchmark with Sample Stream</h2>
            <p class="sub">Generate a realistic multi-format log stream (Laravel, ISO-8601, Nginx) inside Rust to test throughput.</p>
            <form action="{{ route('logs.sample') }}" method="POST">
                @csrf
                <div class="form-row" style="margin-bottom: 12px;">
                    <div style="flex: 1; min-width: 140px;">
                        <label for="sample-lines">Lines to generate</label>
                        <select id="sample-lines" name="lines">
                            <option value="10000">10,000 lines</option>
                            <option value="50000" selected>50,000 lines</option>
                            <option value="100000">100,000 lines</option>
                            <option value="250000">250,000 lines</option>
                        </select>
                    </div>
                    <div style="flex: 1; min-width: 180px;">
                        <label for="sample-store-mode">Persist entries</label>
                        <select id="sample-store-mode" name="store_mode">
                            <option value="errors_and_warnings" selected>Errors &amp; Warnings</option>
                            <option value="errors_only">Errors Only</option>
                            <option value="all">All Levels (max 25k)</option>
                        </select>
                    </div>
                </div>
                <button type="submit" class="btn btn-secondary">Run Rust Stream Benchmark</button>
            </form>
        </section>
    </div>

    <section class="card">
        <h2>Recent Log Batches</h2>
        <p class="sub">Click any batch to filter errors by level, channel, signature, or search query, and export results.</p>

        @if ($batches->isEmpty())
            <p style="color: var(--muted); margin: 12px 0;">No log batches analyzed yet. Upload a log file or run the Rust benchmark above.</p>
        @else
            <div class="table-wrap">
                <table>
                    <thead>
                    <tr>
                        <th>File</th>
                        <th>Size / Lines</th>
                        <th>Severity Breakdown</th>
                        <th>Rust Speed</th>
                        <th>Created</th>
                        <th style="text-align: right;">Actions</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($batches as $batch)
                        <tr>
                            <td>
                                <a href="{{ route('batches.show', $batch) }}" style="font-weight: 600;">{{ $batch->filename }}</a>
                                <div class="mono" style="color: var(--muted);">{{ $batch->source }} · {{ $batch->status }}</div>
                            </td>
                            <td class="mono">
                                {{ $batch->humanSize() }}<br>
                                <span style="color: var(--muted);">{{ number_format($batch->total_lines) }} lines</span>
                            </td>
                            <td>
                                @if ($batch->critical_count > 0)
                                    <span class="badge badge-CRITICAL">CRIT {{ number_format($batch->critical_count) }}</span>
                                @endif
                                <span class="badge badge-ERROR">ERR {{ number_format($batch->error_count) }}</span>
                                <span class="badge badge-WARNING">WARN {{ number_format($batch->warning_count) }}</span>
                                <span class="badge badge-INFO">INFO {{ number_format($batch->info_count) }}</span>
                            </td>
                            <td class="mono">
                                {{ number_format($batch->durationMs(), 2) }} ms<br>
                                <span style="color: var(--accent-2);">{{ number_format($batch->throughputMbPerSec(), 2) }} MB/s · {{ number_format($batch->linesPerSec()) }} lines/s</span>
                            </td>
                            <td class="mono" style="color: var(--muted);">
                                {{ $batch->created_at?->diffForHumans() }}
                            </td>
                            <td style="text-align: right; white-space: nowrap;">
                                <a href="{{ route('batches.show', $batch) }}" class="btn btn-secondary btn-sm">Inspect</a>
                                <form action="{{ route('batches.destroy', $batch) }}" method="POST" style="display: inline;" onsubmit="return confirm('Delete this batch and all stored log entries?');">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>

            <div class="pagination">
                {{ $batches->links() }}
            </div>
        @endif
    </section>
@endsection
