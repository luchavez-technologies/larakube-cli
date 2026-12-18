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

# The starter's .cargo/config.toml keeps build files outside target, away from the dependencies cached here.
ENV CARGO_BUILD_BUILD_DIR=/src/target

# Compiles only the dependencies, so code changes don't rebuild them. The starter has a library and a binary.
COPY Cargo.toml Cargo.lock ./
RUN mkdir src && echo 'fn main() {}' > src/main.rs && touch src/lib.rs \
    && cargo build --release \
    && rm -rf src

COPY --from=node-builder /src/public ./public
COPY --from=node-builder /src/resources ./resources
COPY --from=node-builder /src/storage ./storage
COPY . .

# The stubs' timestamps must not make cargo think the real sources are unchanged.
RUN find src -name '*.rs' -exec touch {} + && cargo build --release \
    && mkdir -p /out \
    && BIN="target/release/$(cargo pkgid | sed 's/.*#//; s/@.*//')" \
    && { [ -f "$BIN" ] || BIN="$(find target/release -maxdepth 1 -type f -executable ! -name '*.so' | head -n1)"; } \
    && cp "$BIN" /out/app

############################################
# Runtime
############################################
FROM ghcr.io/luchavez-technologies/larakube-runtime/rust:1.100 AS deploy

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
