{{-- Laravel Rust production image: multi-stage build with Node, Rust, and the runtime base. --}}
############################################
# Build
############################################
FROM docker.io/library/node:24-alpine AS node-builder
WORKDIR /src

COPY package*.json ./
RUN npm ci

COPY . .
RUN npm run build

############################################
# Rust Build
############################################
FROM docker.io/library/rust:1.100-bookworm AS rust-builder
WORKDIR /src

COPY Cargo.toml Cargo.lock ./
RUN mkdir src && echo 'fn main() {}' > src/main.rs \
    && cargo build --release \
    && rm -rf src

COPY --from=node-builder /src/public ./public
COPY --from=node-builder /src/resources ./resources
COPY --from=node-builder /src/storage ./storage
COPY . .

# The stub's timestamp must not make cargo think the real sources are unchanged.
RUN touch src/main.rs && cargo build --release \
    && mkdir -p /out \
    && BIN="$(find target/release -maxdepth 1 -type f -executable ! -name '*.so' ! -name '*-*' | head -n1)" \
    && cp "${BIN:-target/release/{{ $config->getName() }}}" /out/app

############################################
# Runtime
############################################
FROM ghcr.io/luchavez-technologies/larakube-runtime/rust:1.100-runtime AS deploy

COPY --from=rust-builder /out/app /app/app
COPY --from=node-builder /src/public /app/public
COPY --from=node-builder /src/resources /app/resources
COPY --from=node-builder /src/storage /app/storage

{{-- SSR: copy bootstrap/ssr when present --}}
{{-- COPY --from=node-builder /src/bootstrap/ssr /app/bootstrap/ssr --}}

ENV SERVER_HOST=0.0.0.0
ENV SERVER_PORT=8000
EXPOSE 8000

CMD ["./app"]
