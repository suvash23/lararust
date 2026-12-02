use axum::{extract::State, Json};
use chrono::{DateTime, Utc};
use serde::{Deserialize, Serialize};
use sha2::{Digest, Sha256};
use sqlx::FromRow;
use std::time::Instant;
use uuid::Uuid;

use crate::{error::AppError, AppState};

#[derive(Deserialize)]
pub struct HashRequest {
    pub payload: String,
    #[serde(default = "default_true")]
    pub persist: bool,
}

fn default_true() -> bool {
    true
}

#[derive(Serialize)]
pub struct HashResponse {
    pub id: Uuid,
    pub algorithm: &'static str,
    pub digest: String,
    pub input_bytes: usize,
    pub duration_us: i64,
    pub persisted: bool,
    pub created_at: DateTime<Utc>,
}

#[derive(Deserialize)]
pub struct StatsRequest {
    pub values: Vec<f64>,
}

#[derive(Serialize)]
pub struct StatsResponse {
    pub count: usize,
    pub sum: f64,
    pub mean: f64,
    pub min: f64,
    pub max: f64,
    pub median: f64,
    pub std_dev: f64,
    pub duration_us: i64,
}

#[derive(Serialize, FromRow)]
pub struct ComputeLog {
    pub id: Uuid,
    pub operation: String,
    pub input_bytes: i64,
    pub result_summary: String,
    pub duration_us: i64,
    pub created_at: DateTime<Utc>,
}

pub async fn hash_payload(
    State(state): State<AppState>,
    Json(body): Json<HashRequest>,
) -> Result<Json<HashResponse>, AppError> {
    if body.payload.is_empty() {
        return Err(AppError::BadRequest("payload must not be empty".to_string()));
    }

    let started = Instant::now();
    let mut hasher = Sha256::new();
    hasher.update(body.payload.as_bytes());
    let digest = hex::encode(hasher.finalize());
    let duration_us = started.elapsed().as_micros() as i64;

    let id = Uuid::new_v4();
    let input_bytes = body.payload.len();
    let created_at = Utc::now();

    if body.persist {
        sqlx::query(
            r#"
            INSERT INTO rust_compute_logs (id, operation, input_bytes, result_summary, duration_us, created_at)
            VALUES ($1, $2, $3, $4, $5, $6)
            "#,
        )
        .bind(id)
        .bind("sha256")
        .bind(input_bytes as i64)
        .bind(&digest)
        .bind(duration_us)
        .bind(created_at)
        .execute(&state.db)
        .await?;
    }

    Ok(Json(HashResponse {
        id,
        algorithm: "sha256",
        digest,
        input_bytes,
        duration_us,
        persisted: body.persist,
        created_at,
    }))
}

pub async fn compute_stats(
    Json(body): Json<StatsRequest>,
) -> Result<Json<StatsResponse>, AppError> {
    if body.values.is_empty() {
        return Err(AppError::BadRequest("values must not be empty".to_string()));
    }
    if body.values.iter().any(|v| !v.is_finite()) {
        return Err(AppError::BadRequest(
            "values must contain only finite numbers".to_string(),
        ));
    }

    let started = Instant::now();
    let count = body.values.len();
    let sum: f64 = body.values.iter().sum();
    let mean = sum / count as f64;

    let mut sorted = body.values.clone();
    sorted.sort_by(|a, b| a.total_cmp(b));
    let min = sorted[0];
    let max = sorted[count - 1];
    let median = if count % 2 == 1 {
        sorted[count / 2]
    } else {
        (sorted[count / 2 - 1] + sorted[count / 2]) / 2.0
    };

    let variance = body
        .values
        .iter()
        .map(|v| {
            let diff = v - mean;
            diff * diff
        })
        .sum::<f64>()
        / count as f64;
    let std_dev = variance.sqrt();
    let duration_us = started.elapsed().as_micros() as i64;

    Ok(Json(StatsResponse {
        count,
        sum,
        mean,
        min,
        max,
        median,
        std_dev,
        duration_us,
    }))
}

pub async fn list_logs(
    State(state): State<AppState>,
) -> Result<Json<Vec<ComputeLog>>, AppError> {
    let logs = sqlx::query_as::<_, ComputeLog>(
        r#"
        SELECT id, operation, input_bytes, result_summary, duration_us, created_at
        FROM rust_compute_logs
        ORDER BY created_at DESC
        LIMIT 20
        "#,
    )
    .fetch_all(&state.db)
    .await?;

    Ok(Json(logs))
}
