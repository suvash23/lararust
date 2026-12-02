FROM rust:1-slim-bookworm AS builder

WORKDIR /app

# Cache dependency compilation
COPY Cargo.toml ./
RUN mkdir -p src && echo 'fn main() {}' > src/main.rs
RUN cargo build --release && rm -rf src

# Build the actual service
COPY src ./src
RUN touch src/main.rs && cargo build --release

FROM debian:bookworm-slim

RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates curl \
    && rm -rf /var/lib/apt/lists/*

COPY --from=builder /app/target/release/lararust-service /usr/local/bin/lararust-service

EXPOSE 8081

CMD ["lararust-service"]
