<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'LaraRust Log Analyzer')</title>
    <style>
        :root {
            --bg: #0b1020;
            --panel: #131a2e;
            --panel-2: #19223b;
            --border: #273353;
            --text: #e6ecf8;
            --muted: #93a3c7;
            --accent: #f97316;
            --accent-2: #38bdf8;
            --crit: #ef4444;
            --err: #fb7185;
            --warn: #f59e0b;
            --info: #38bdf8;
            --debug: #94a3b8;
            --ok: #22c55e;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: ui-sans-serif, system-ui, -apple-system, Segoe UI, Roboto, sans-serif;
            background: radial-gradient(circle at top right, #182342 0%, var(--bg) 55%);
            color: var(--text);
            min-height: 100vh;
            line-height: 1.5;
        }
        a { color: var(--accent-2); text-decoration: none; }
        a:hover { text-decoration: underline; }
        .container { max-width: 1220px; margin: 0 auto; padding: 24px 20px 48px; }
        .topbar {
            display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between;
            gap: 16px; padding-bottom: 20px; border-bottom: 1px solid var(--border); margin-bottom: 24px;
        }
        .brand { display: flex; align-items: center; gap: 12px; }
        .brand-logo {
            width: 38px; height: 38px; border-radius: 10px;
            background: linear-gradient(135deg, var(--accent), #ef4444);
            display: grid; place-items: center; font-weight: 800; color: #fff; font-size: 16px;
        }
        .brand h1 { margin: 0; font-size: 20px; letter-spacing: -0.02em; }
        .brand p { margin: 0; font-size: 13px; color: var(--muted); }
        .status-pill {
            display: inline-flex; align-items: center; gap: 8px; padding: 6px 12px;
            border-radius: 999px; background: var(--panel); border: 1px solid var(--border);
            font-size: 12px; font-weight: 600;
        }
        .dot { width: 8px; height: 8px; border-radius: 50%; }
        .dot-ok { background: var(--ok); box-shadow: 0 0 8px var(--ok); }
        .dot-bad { background: var(--crit); box-shadow: 0 0 8px var(--crit); }
        .grid { display: grid; gap: 16px; }
        .grid-4 { grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); }
        .grid-2 { grid-template-columns: repeat(auto-fit, minmax(340px, 1fr)); }
        .card {
            background: var(--panel); border: 1px solid var(--border);
            border-radius: 12px; padding: 18px 20px;
        }
        .card h2 { margin: 0 0 6px; font-size: 16px; }
        .card .sub { margin: 0 0 14px; font-size: 13px; color: var(--muted); }
        .kpi-label { font-size: 12px; text-transform: uppercase; letter-spacing: 0.06em; color: var(--muted); }
        .kpi-value { font-size: 28px; font-weight: 700; margin-top: 4px; font-variant-numeric: tabular-nums; }
        .kpi-sub { font-size: 12px; color: var(--muted); margin-top: 2px; }
        .alert {
            padding: 12px 16px; border-radius: 10px; margin-bottom: 18px; font-size: 14px;
            border: 1px solid;
        }
        .alert-ok { background: rgba(34, 197, 94, 0.12); border-color: rgba(34, 197, 94, 0.4); color: #bbf7d0; }
        .alert-err { background: rgba(239, 68, 68, 0.12); border-color: rgba(239, 68, 68, 0.4); color: #fecaca; }
        label { display: block; font-size: 12px; color: var(--muted); margin-bottom: 6px; font-weight: 600; }
        input[type="text"], input[type="number"], input[type="file"], select {
            width: 100%; padding: 9px 12px; border-radius: 8px;
            border: 1px solid var(--border); background: var(--panel-2); color: var(--text);
            font-size: 14px;
        }
        .form-row { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; }
        .btn {
            display: inline-flex; align-items: center; justify-content: center; gap: 6px;
            padding: 9px 16px; border-radius: 8px; border: 1px solid transparent;
            font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none;
        }
        .btn:hover { text-decoration: none; opacity: 0.92; }
        .btn-primary { background: var(--accent); color: #fff; }
        .btn-secondary { background: var(--panel-2); border-color: var(--border); color: var(--text); }
        .btn-danger { background: rgba(239, 68, 68, 0.16); border-color: rgba(239, 68, 68, 0.4); color: #fca5a5; }
        .btn-sm { padding: 5px 10px; font-size: 12px; }
        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        th, td { padding: 10px 12px; text-align: left; border-bottom: 1px solid var(--border); vertical-align: top; }
        th { font-size: 11px; text-transform: uppercase; letter-spacing: 0.06em; color: var(--muted); }
        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; font-size: 12px; }
        .badge {
            display: inline-block; padding: 2px 8px; border-radius: 999px;
            font-size: 11px; font-weight: 700; letter-spacing: 0.03em;
        }
        .badge-CRITICAL { background: rgba(239, 68, 68, 0.2); color: #fca5a5; border: 1px solid rgba(239, 68, 68, 0.45); }
        .badge-ERROR { background: rgba(251, 113, 133, 0.18); color: #fda4af; border: 1px solid rgba(251, 113, 133, 0.4); }
        .badge-WARNING { background: rgba(245, 158, 11, 0.18); color: #fcd34d; border: 1px solid rgba(245, 158, 11, 0.4); }
        .badge-INFO { background: rgba(56, 189, 248, 0.15); color: #7dd3fc; border: 1px solid rgba(56, 189, 248, 0.35); }
        .badge-DEBUG { background: rgba(148, 163, 184, 0.15); color: #cbd5e1; border: 1px solid rgba(148, 163, 184, 0.3); }
        .pagination { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 16px; align-items: center; }
        .pagination nav { width: 100%; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; }
        .pagination svg { width: 16px; height: 16px; vertical-align: middle; }
        .pagination a, .pagination span[aria-current="page"] > span, .pagination span[aria-disabled="true"] > span {
            display: inline-flex; align-items: center; justify-content: center;
            padding: 5px 10px; border-radius: 6px; border: 1px solid var(--border);
            background: var(--panel-2); color: var(--text); font-size: 12px;
        }
        .pagination span[aria-current="page"] > span { background: var(--accent); border-color: var(--accent); color: #fff; font-weight: 700; }
        .pagination span[aria-disabled="true"] > span { opacity: 0.45; }
        .pagination p { margin: 0; font-size: 12px; color: var(--muted); }
        details summary { cursor: pointer; color: var(--muted); font-size: 12px; }
        pre {
            margin: 8px 0 0; padding: 10px; border-radius: 8px;
            background: #090d1a; border: 1px solid var(--border);
            overflow-x: auto; white-space: pre-wrap; word-break: break-word; font-size: 12px;
        }
    </style>
</head>
<body>
<div class="container">
    <header class="topbar">
        <a href="{{ route('dashboard') }}" class="brand" style="color: inherit; text-decoration: none;">
            <div class="brand-logo">LR</div>
            <div>
                <h1>LaraRust Log Analyzer</h1>
                <p>Laravel dashboard &amp; filtering + Rust streaming parser</p>
            </div>
        </a>
        @yield('topbar_right')
    </header>

    @if (session('status'))
        <div class="alert alert-ok">{{ session('status') }}</div>
    @endif

    @if ($errors->any())
        <div class="alert alert-err">
            @foreach ($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    @yield('content')
</div>
</body>
</html>
