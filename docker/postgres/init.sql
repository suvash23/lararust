CREATE TABLE IF NOT EXISTS rust_compute_logs (
    id UUID PRIMARY KEY,
    operation VARCHAR(64) NOT NULL,
    input_bytes BIGINT NOT NULL,
    result_summary TEXT NOT NULL,
    duration_us BIGINT NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
