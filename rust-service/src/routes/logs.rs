use axum::{
    extract::{Multipart, Query, State},
    Json,
};
use chrono::Utc;
use futures_util::TryStreamExt;
use serde::{Deserialize, Serialize};
use sqlx::PgPool;
use std::time::Instant;
use tokio::io::{AsyncBufReadExt, BufReader};
use tokio_util::io::StreamReader;
use uuid::Uuid;

use crate::{
    error::AppError,
    parser::{parse_log_line, ParsedLine, PatternSummary, StoreMode, StreamStats},
    AppState,
};

const DB_BATCH_SIZE: usize = 500;
const STREAM_BUF_BYTES: usize = 64 * 1024;
const MAX_STORED_ENTRIES: i64 = 25_000;

#[derive(Deserialize)]
pub struct AnalyzeQuery {
    pub source: Option<String>,
    pub store_mode: Option<String>,
    pub filename: Option<String>,
}

#[derive(Deserialize)]
pub struct SampleRequest {
    pub lines: Option<usize>,
    pub store_mode: Option<String>,
}

#[derive(Serialize)]
pub struct AnalyzeResponse {
    pub batch_id: Uuid,
    pub filename: String,
    pub source: String,
    pub store_mode: String,
    pub total_bytes: i64,
    pub total_lines: i64,
    pub stored_entries: i64,
    pub critical_count: i64,
    pub error_count: i64,
    pub warning_count: i64,
    pub info_count: i64,
    pub debug_count: i64,
    pub duration_us: i64,
    pub throughput_mb_per_sec: f64,
    pub lines_per_sec: f64,
    pub top_patterns: Vec<PatternSummary>,
}

/// Stream a multipart `file` upload line-by-line with O(1) memory, parse errors/warnings,
/// and flush matching entries to PostgreSQL in UNNEST batches.
pub async fn analyze_upload(
    State(state): State<AppState>,
    Query(query): Query<AnalyzeQuery>,
    mut multipart: Multipart,
) -> Result<Json<AnalyzeResponse>, AppError> {
    let mut source = query.source.unwrap_or_else(|| "upload".to_string());
    let mut store_mode_raw = query.store_mode;
    let mut filename_override = query.filename;

    while let Some(field) = multipart
        .next_field()
        .await
        .map_err(|e| AppError::BadRequest(format!("Invalid multipart stream: {e}")))?
    {
        let field_name = field.name().unwrap_or("").to_string();

        if field_name == "source" {
            if let Ok(val) = field.text().await {
                if !val.trim().is_empty() {
                    source = val.trim().to_string();
                }
            }
            continue;
        }

        if field_name == "store_mode" {
            if let Ok(val) = field.text().await {
                store_mode_raw = Some(val.trim().to_string());
            }
            continue;
        }

        if field_name != "file" {
            continue;
        }

        let filename = filename_override
            .take()
            .or_else(|| field.file_name().map(|s| s.to_string()))
            .filter(|s| !s.trim().is_empty())
            .unwrap_or_else(|| "uploaded.log".to_string());

        let store_mode = StoreMode::parse(store_mode_raw.as_deref());
        let batch_id = Uuid::new_v4();

        create_processing_batch(&state.db, batch_id, &filename, &source).await?;

        let started = Instant::now();
        let stream = field.map_err(std::io::Error::other);
        let reader = StreamReader::new(stream);
        let mut buf_reader = BufReader::with_capacity(STREAM_BUF_BYTES, reader);

        let mut stats = StreamStats::default();
        let mut line_buf: Vec<u8> = Vec::with_capacity(1024);
        let mut pending: Vec<ParsedLine> = Vec::with_capacity(DB_BATCH_SIZE);
        let mut stored_entries: i64 = 0;

        let process_result: Result<(), AppError> = async {
            let mut line_number: i64 = 0;

            loop {
                line_buf.clear();
                let bytes_read = buf_reader
                    .read_until(b'\n', &mut line_buf)
                    .await
                    .map_err(|e| AppError::Internal(format!("Stream read failed: {e}")))?;

                if bytes_read == 0 {
                    break;
                }

                line_number += 1;
                stats.total_bytes += bytes_read as i64;

                let raw = String::from_utf8_lossy(&line_buf);
                let parsed = parse_log_line(line_number, &raw);
                stats.record(&parsed);

                if store_mode.should_persist(parsed.level) && stored_entries < MAX_STORED_ENTRIES {
                    pending.push(parsed);
                    stored_entries += 1;

                    if pending.len() >= DB_BATCH_SIZE {
                        flush_entries_batch(&state.db, batch_id, &mut pending).await?;
                    }
                }
            }

            if !pending.is_empty() {
                flush_entries_batch(&state.db, batch_id, &mut pending).await?;
            }

            Ok(())
        }
        .await;

        if let Err(err) = process_result {
            let _ = mark_batch_failed(&state.db, batch_id).await;
            return Err(err);
        }

        let duration_us = started.elapsed().as_micros().max(1) as i64;
        let top_patterns = stats.top_patterns(10);

        finalize_batch(&state.db, batch_id, &stats, duration_us, &top_patterns).await?;

        return Ok(Json(build_response(
            batch_id,
            filename,
            source,
            store_mode,
            &stats,
            stored_entries,
            duration_us,
            top_patterns,
        )));
    }

    Err(AppError::BadRequest(
        "Multipart form must include a 'file' field".to_string(),
    ))
}

/// Generate a synthetic multi-format log stream in memory and run the exact same
/// parsing + bulk UNNEST insert pipeline so users can benchmark Rust throughput.
pub async fn analyze_sample(
    State(state): State<AppState>,
    Json(body): Json<SampleRequest>,
) -> Result<Json<AnalyzeResponse>, AppError> {
    let total_to_generate = body.lines.unwrap_or(50_000).clamp(100, 250_000);
    let store_mode = StoreMode::parse(body.store_mode.as_deref());
    let batch_id = Uuid::new_v4();
    let filename = format!("sample-{total_to_generate}-lines.log");
    let source = "sample".to_string();

    create_processing_batch(&state.db, batch_id, &filename, &source).await?;

    let started = Instant::now();
    let mut stats = StreamStats::default();
    let mut pending: Vec<ParsedLine> = Vec::with_capacity(DB_BATCH_SIZE);
    let mut stored_entries: i64 = 0;

    for idx in 1..=total_to_generate {
        let line = synthetic_log_line(idx);
        stats.total_bytes += line.len() as i64 + 1;

        let parsed = parse_log_line(idx as i64, &line);
        stats.record(&parsed);

        if store_mode.should_persist(parsed.level) && stored_entries < MAX_STORED_ENTRIES {
            pending.push(parsed);
            stored_entries += 1;

            if pending.len() >= DB_BATCH_SIZE {
                flush_entries_batch(&state.db, batch_id, &mut pending).await?;
            }
        }
    }

    if !pending.is_empty() {
        flush_entries_batch(&state.db, batch_id, &mut pending).await?;
    }

    let duration_us = started.elapsed().as_micros().max(1) as i64;
    let top_patterns = stats.top_patterns(10);

    finalize_batch(&state.db, batch_id, &stats, duration_us, &top_patterns).await?;

    Ok(Json(build_response(
        batch_id,
        filename,
        source,
        store_mode,
        &stats,
        stored_entries,
        duration_us,
        top_patterns,
    )))
}

async fn create_processing_batch(
    db: &PgPool,
    batch_id: Uuid,
    filename: &str,
    source: &str,
) -> Result<(), AppError> {
    let now = Utc::now();
    sqlx::query(
        r#"
        INSERT INTO log_batches (
            id, filename, source, status, total_bytes, total_lines,
            critical_count, error_count, warning_count, info_count, debug_count,
            duration_us, top_patterns, created_at, updated_at
        )
        VALUES ($1, $2, $3, 'processing', 0, 0, 0, 0, 0, 0, 0, 0, '[]'::jsonb, $4, $4)
        "#,
    )
    .bind(batch_id)
    .bind(filename)
    .bind(source)
    .bind(now)
    .execute(db)
    .await?;

    Ok(())
}

async fn finalize_batch(
    db: &PgPool,
    batch_id: Uuid,
    stats: &StreamStats,
    duration_us: i64,
    top_patterns: &[PatternSummary],
) -> Result<(), AppError> {
    let patterns_json = serde_json::to_value(top_patterns)
        .map_err(|e| AppError::Internal(format!("Failed to serialize patterns: {e}")))?;

    sqlx::query(
        r#"
        UPDATE log_batches
        SET status = 'completed',
            total_bytes = $2,
            total_lines = $3,
            critical_count = $4,
            error_count = $5,
            warning_count = $6,
            info_count = $7,
            debug_count = $8,
            duration_us = $9,
            top_patterns = $10,
            updated_at = NOW()
        WHERE id = $1
        "#,
    )
    .bind(batch_id)
    .bind(stats.total_bytes)
    .bind(stats.total_lines)
    .bind(stats.critical_count)
    .bind(stats.error_count)
    .bind(stats.warning_count)
    .bind(stats.info_count)
    .bind(stats.debug_count)
    .bind(duration_us)
    .bind(patterns_json)
    .execute(db)
    .await?;

    Ok(())
}

async fn mark_batch_failed(db: &PgPool, batch_id: Uuid) -> Result<(), sqlx::Error> {
    sqlx::query("UPDATE log_batches SET status = 'failed', updated_at = NOW() WHERE id = $1")
        .bind(batch_id)
        .execute(db)
        .await?;
    Ok(())
}

/// Bulk-insert up to DB_BATCH_SIZE parsed entries in a single PostgreSQL round-trip via UNNEST.
async fn flush_entries_batch(
    db: &PgPool,
    batch_id: Uuid,
    pending: &mut Vec<ParsedLine>,
) -> Result<(), AppError> {
    if pending.is_empty() {
        return Ok(());
    }

    let count = pending.len();
    let batch_ids = vec![batch_id; count];
    let mut line_numbers = Vec::with_capacity(count);
    let mut levels = Vec::with_capacity(count);
    let mut channels = Vec::with_capacity(count);
    let mut logged_ats = Vec::with_capacity(count);
    let mut signatures = Vec::with_capacity(count);
    let mut messages = Vec::with_capacity(count);
    let mut raw_lines = Vec::with_capacity(count);

    for item in pending.drain(..) {
        line_numbers.push(item.line_number);
        levels.push(item.level.as_str().to_string());
        channels.push(item.channel);
        logged_ats.push(item.logged_at);
        signatures.push(item.signature);
        messages.push(item.message);
        raw_lines.push(item.raw_line);
    }

    sqlx::query(
        r#"
        INSERT INTO log_entries (
            batch_id, line_number, level, channel, logged_at, signature, message, raw_line, created_at
        )
        SELECT
            t.batch_id, t.line_number, t.level, t.channel, t.logged_at, t.signature, t.message, t.raw_line, NOW()
        FROM UNNEST(
            $1::uuid[],
            $2::bigint[],
            $3::varchar[],
            $4::varchar[],
            $5::varchar[],
            $6::varchar[],
            $7::text[],
            $8::text[]
        ) AS t(batch_id, line_number, level, channel, logged_at, signature, message, raw_line)
        "#,
    )
    .bind(&batch_ids)
    .bind(&line_numbers)
    .bind(&levels)
    .bind(&channels)
    .bind(&logged_ats)
    .bind(&signatures)
    .bind(&messages)
    .bind(&raw_lines)
    .execute(db)
    .await?;

    Ok(())
}

fn build_response(
    batch_id: Uuid,
    filename: String,
    source: String,
    store_mode: StoreMode,
    stats: &StreamStats,
    stored_entries: i64,
    duration_us: i64,
    top_patterns: Vec<PatternSummary>,
) -> AnalyzeResponse {
    let secs = duration_us as f64 / 1_000_000.0;
    let throughput_mb_per_sec = (stats.total_bytes as f64 / (1024.0 * 1024.0)) / secs;
    let lines_per_sec = stats.total_lines as f64 / secs;
    let mode_label = match store_mode {
        StoreMode::ErrorsOnly => "errors_only",
        StoreMode::ErrorsAndWarnings => "errors_and_warnings",
        StoreMode::All => "all",
    };

    AnalyzeResponse {
        batch_id,
        filename,
        source,
        store_mode: mode_label.to_string(),
        total_bytes: stats.total_bytes,
        total_lines: stats.total_lines,
        stored_entries,
        critical_count: stats.critical_count,
        error_count: stats.error_count,
        warning_count: stats.warning_count,
        info_count: stats.info_count,
        debug_count: stats.debug_count,
        duration_us,
        throughput_mb_per_sec: (throughput_mb_per_sec * 100.0).round() / 100.0,
        lines_per_sec: lines_per_sec.round(),
        top_patterns,
    }
}

fn synthetic_log_line(idx: usize) -> String {
    let sec = idx % 60;
    let min = (idx / 60) % 60;
    let hour = (idx / 3600) % 24;
    let ts = format!("2026-12-02 {hour:02}:{min:02}:{sec:02}");

    match idx % 100 {
        0 => format!("[{ts}] production.CRITICAL: Payment gateway circuit breaker opened for shard {}", idx % 4),
        7 | 23 => format!("[{ts}] production.ERROR: Connection refused to Postgres replica 10.0.2.{} on attempt {}", (idx % 5) + 10, (idx % 3) + 1),
        41 => format!("[{ts}] queue.ERROR: Job App\\Jobs\\ProcessInvoice failed for order {} after 30s timeout", 10000 + idx),
        63 => format!("2026-12-02T{hour:02}:{min:02}:{sec:02}Z ERROR [auth] JWT signature verification failed for user \"usr_{}\"", idx % 900),
        12 | 35 | 58 | 84 => format!("[{ts}] cache.WARNING: Redis latency spike {}ms on key session:{}", 120 + (idx % 90), idx % 500),
        90 => format!("2026-12-02T{hour:02}:{min:02}:{sec:02}Z WARN [nginx] Upstream 10.0.3.{} returned 429 rate limit", idx % 8),
        n if n % 7 == 0 => format!("[{ts}] local.DEBUG: SQL query executed in {}ms for request {}", 2 + (idx % 15), idx),
        _ => format!("[{ts}] production.INFO: HTTP GET /api/orders/{} completed 200 OK in {}ms", idx % 2000, 8 + (idx % 35)),
    }
}
