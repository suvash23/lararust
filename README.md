# LaraRust — High-Performance Log Analyzer (Laravel + Rust + PostgreSQL)

A practical **Laravel 13 + Rust (Axum + Tokio + SQLx) + PostgreSQL** application demonstrating how PHP/Laravel and Rust complement each other:

- **Laravel:** Web dashboard, log batch management, multi-criteria filtering (`level`, `channel`, `signature`, full-text `q`), CSV/JSON streaming exports, and REST API.
- **Rust (`rust-service`):** Constant-memory streaming log ingestion, zero-regex linear line parsing, error signature normalization, and bulk PostgreSQL `UNNEST` inserts.

---

## Architecture & What You Learn

```
Browser / API Client ──▶ Laravel (http://localhost:8082)
                             │  streams file handle (fopen) via multipart
                             ▼
                         Rust Axum Engine (http://rust-service:8081)
                             │  1. StreamReader + 64 KB BufReader (O(1) RAM)
                             │  2. Linear parser & signature normalizer
                             │  3. 500-row PostgreSQL UNNEST batch inserts
                             ▼
                         PostgreSQL 16 (localhost:5434 -> postgres:5432)
                             ▲
                             │  Eloquent filtering, pagination & CSV/JSON export
                         Laravel Dashboard & API
```

### Key High-Performance Concepts Implemented

1. **Streaming vs. Buffering (`rust-service/src/routes/logs.rs` & `laravel/app/Services/RustServiceClient.php`)**
   - Laravel opens uploaded files via `fopen(..., 'rb')` and streams them to Rust instead of calling `file_get_contents()`.
   - Rust wraps the incoming Axum `Multipart` field stream in `StreamReader` + `BufReader` (`64 KB` buffer) and reuses a single `Vec<u8>` line buffer (`read_until(b'\n', &mut line_buf)`), keeping memory flat regardless of file size (up to `256 MB` per upload).
2. **Predictable Parsing Without Regex Backtracking (`rust-service/src/parser.rs`)**
   - Parses Laravel/Monolog lines (`[YYYY-MM-DD HH:MM:SS] channel.LEVEL: ...`), ISO-8601/bracketed structured logs, and HTTP/Nginx/fallback lines in a single linear pass.
   - Collapses numbers, UUIDs/IDs, IPv4 addresses, and quoted strings into normalized signatures (e.g. `Connection refused for user <num>`) so recurring failures surface in `top_patterns`.
3. **Bulk Database Writes (`UNNEST`)**
   - Instead of executing thousands of individual `INSERT` statements, Rust flushes parsed entries in `500`-row chunks via PostgreSQL `UNNEST(...)` (capped at `25,000` stored entries per batch, while still counting 100% of lines in the stream).

---

## Services & Ports

| Service | Container | Host Port | Internal URL | Notes |
| --- | --- | --- | --- | --- |
| Laravel Dashboard & API | `lararust-laravel` | `8082` | `http://laravel:8080` | PHP 8.3 Alpine + Artisan serve |
| Rust Axum Service | `lararust-rust` | `8081` | `http://rust-service:8081` | Axum + Tokio + SQLx |
| PostgreSQL 16 | `lararust-postgres` | `5434` | `postgres:5432` | DB `lararust`, User `lararust`, Pass `lararust_secret` |

---

## Project Structure

```
lararust/
├── docker-compose.yml
├── docker/
│   ├── laravel/Dockerfile              # php:8.3-cli-alpine + pdo_pgsql + 256M upload limits
│   ├── rust/Dockerfile                 # Multi-stage Rust builder with BuildKit cache mounts
│   └── postgres/init.sql
├── laravel/
│   ├── app/
│   │   ├── Http/Controllers/
│   │   │   ├── LogDashboardController.php
│   │   │   └── Api/
│   │   │       ├── LogAnalyzerApiController.php
│   │   │       └── RustBridgeController.php
│   │   ├── Models/
│   │   │   ├── LogBatch.php
│   │   │   └── LogEntry.php
│   │   └── Services/RustServiceClient.php
│   ├── database/migrations/
│   │   ├── 2026_12_02_000001_create_log_batches_table.php
│   │   └── 2026_12_02_000002_create_log_entries_table.php
│   ├── resources/views/
│   │   ├── layouts/app.blade.php
│   │   └── logs/{index,show}.blade.php
│   ├── routes/{web,api}.php
│   └── tests/Feature/
│       ├── LogAnalyzerTest.php
│       └── RustBridgeTest.php
└── rust-service/
    ├── Cargo.toml
    └── src/
        ├── main.rs                     # Router, PgPool, 256MB body limit, graceful shutdown
        ├── config.rs
        ├── error.rs
        ├── parser.rs                   # Linear log parser & signature normalizer + unit tests
        └── routes/
            ├── health.rs
            ├── compute.rs              # Starter compute endpoints (hash, stats, logs)
            └── logs.rs                 # Streaming upload analyzer, sample benchmark, UNNEST inserts
```

---

## Quick Start

1. Start Docker Desktop / Docker Engine, then build and start the stack:

```bash
cd /home/suvash/dev_project/lararust
docker compose up -d --build
```

2. Open the Laravel dashboard at **http://localhost:8082**:
   - Click **Run Rust Stream Benchmark** to generate & parse `10,000`–`250,000` lines and inspect throughput (`MB/s` and `lines/sec`), **or**
   - Upload any `.log` / `.txt` file (up to `256 MB`).
   - Choose what to persist in PostgreSQL (`store_mode`):
     - `errors_and_warnings` *(default)* — counts all lines, persists `CRITICAL`, `ERROR`, and `WARNING`
     - `errors_only` — counts all lines, persists `CRITICAL` and `ERROR`
     - `all` — persists all levels up to `25,000` rows

### Production Release Build (Rust)

By default, `docker/rust/Dockerfile` builds Rust with the `dev` profile (`cargo build`) and BuildKit cache mounts for fast local iteration. To benchmark maximum Rust release throughput:

```bash
docker compose build --build-arg CARGO_FLAG=--release --build-arg TARGET_DIR=release rust-service
docker compose up -d rust-service
```

---

## API Reference

### Laravel Endpoints (`http://localhost:8082/api`)

| Method | Endpoint | Description |
| --- | --- | --- |
| `GET` | `/api/health` | Checks Laravel, PostgreSQL, and Rust service health |
| `GET` | `/api/logs/batches` | Paginated list of analyzed log batches |
| `POST` | `/api/logs/analyze` | Multipart upload (`file`, optional `store_mode`) streamed to Rust |
| `POST` | `/api/logs/sample` | Generates & parses `100`–`250,000` synthetic lines (`{"lines": 50000}`) |
| `GET` | `/api/logs/batches/{id}` | Batch metadata + filtered entries (`level`, `channel`, `signature`, `q`, `per_page`) |
| `DELETE` | `/api/logs/batches/{id}` | Deletes batch and cascades stored entries |

### Web Routes (`http://localhost:8082`)

- `GET /` — Dashboard, KPIs, upload & benchmark forms, recent batches
- `GET /batches/{id}` — Telemetry, clickable top error signatures, filter bar, raw line inspector
- `GET /batches/{id}/export?format=csv|json` — Streamed export of filtered entries

### Quick `curl` Examples

```bash
# Full-stack health check
curl http://localhost:8082/api/health

# Run a 50,000-line Rust benchmark
curl -X POST http://localhost:8082/api/logs/sample \
  -H "Content-Type: application/json" \
  -d '{"lines": 50000, "store_mode": "errors_and_warnings"}'

# Upload a real log file
curl -X POST http://localhost:8082/api/logs/analyze \
  -F "store_mode=errors_and_warnings" \
  -F "file=@/path/to/laravel.log"

# Filter entries in a batch
curl "http://localhost:8082/api/logs/batches/<batch-uuid>?level=ERROR&q=timeout"
```

---

## Tests

### Laravel Feature & Unit Tests

```bash
cd /home/suvash/dev_project/lararust/laravel
php artisan test
```

### Rust Unit Tests (via Docker)

```bash
docker run --rm -v /home/suvash/dev_project/lararust/rust-service:/app -w /app rust:1-slim-bookworm cargo test
```
