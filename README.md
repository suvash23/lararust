# LaraRust — Laravel + Rust (Axum) + PostgreSQL Starter

A clean starter template combining **Laravel 13** (API/web orchestration) with a **Rust (Axum + SQLx)** microservice over **REST/HTTP**, backed by **PostgreSQL** and **Docker Compose**.

## Architecture

```
Client ──▶ Laravel (http://localhost:8080)
               │
               ├──▶ PostgreSQL (postgres:5432)
               │
               └──▶ Rust Axum Service (http://rust-service:8081 / localhost:8081)
                        └──▶ PostgreSQL (postgres:5432)
```

## Project Layout

- `docker-compose.yml` — Runs `postgres` (PostgreSQL 16), `rust-service` (Axum), and `laravel` (PHP 8.3).
- `laravel/` — Laravel 13 application with `App\Services\RustServiceClient` and `RustBridgeController`.
- `rust-service/` — Rust Axum + Tokio + SQLx service exposing `/health` and `/api/v1/compute/*`.
- `docker/` — Dockerfiles for Laravel & Rust plus PostgreSQL init SQL.

## Quick Start

1. Start Docker Desktop (or the Docker daemon), then build and boot the stack:

```bash
cd /home/suvash/dev_project/lararust
docker compose up --build
```

2. Test the endpoints:

```bash
# Full-stack health check (Laravel -> Postgres & Rust -> Postgres)
curl http://localhost:8080/api/health

# Hash payload via Laravel -> Rust (and persist log in Postgres)
curl -X POST http://localhost:8080/api/compute/hash \
  -H "Content-Type: application/json" \
  -d '{"payload": "hello from laravel and rust"}'

# Compute statistics via Laravel -> Rust
curl -X POST http://localhost:8080/api/compute/stats \
  -H "Content-Type: application/json" \
  -d '{"values": [10, 20, 35, 50, 85]}'

# List compute logs stored by Rust in PostgreSQL
curl http://localhost:8080/api/compute/logs
```

3. Run Laravel tests locally:

```bash
cd laravel
php artisan test
```
# lararust
