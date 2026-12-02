# syntax=docker/dockerfile:1.7
FROM rust:1-slim-bookworm AS builder

WORKDIR /app

# Cache dependency resolution & compilation across rebuilds via BuildKit mounts.
# Uses dev profile by default for fast iteration; pass --build-arg CARGO_FLAG=--release for prod.
ARG CARGO_FLAG=
ARG TARGET_DIR=debug

COPY Cargo.toml ./
RUN mkdir -p src && echo 'fn main() {}' > src/main.rs
RUN --mount=type=cache,target=/usr/local/cargo/registry \
    --mount=type=cache,target=/app/target \
    cargo build ${CARGO_FLAG} && rm -rf src

COPY src ./src
RUN --mount=type=cache,target=/usr/local/cargo/registry \
    --mount=type=cache,target=/app/target \
    touch src/main.rs && cargo build ${CARGO_FLAG} && \
    cp /app/target/${TARGET_DIR}/lararust-service /usr/local/bin/lararust-service

FROM debian:bookworm-slim

RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates curl \
    && rm -rf /var/lib/apt/lists/*

COPY --from=builder /usr/local/bin/lararust-service /usr/local/bin/lararust-service

EXPOSE 8081

CMD ["lararust-service"]
