# 0051: Laravel applications use PHP, Go, or Rust

**Status:** Accepted

## Context

The Laravel CLI can scaffold Laravel applications in PHP, Go, and Rust. LaraKube already has a PHP-specific path built around Composer, PHP extensions, and ServerSideUp. Treating Go and Rust as variants of that path would spread language checks through PHP-only behavior.

The CLI also had separate Gin and Axum scaffolders. Those produced unrelated Go and Rust services, without Laravel's database URL, migration, queue, and scheduler conventions.

## Decision

1. Represent the three Laravel targets as distinct frameworks: `laravel`, `laravel-go`, and `laravel-rust`. `larakube new --php`, `larakube new --go`, and `larakube new --rust` select the target; headless invocations must specify one.
2. Use the Laravel CLI for project creation. For Go and Rust, use the one on the developer's computer when it, npm and the language's toolchain are installed: `laravel new` compiles the app, and only a compile there is reused by `cargo run` or `go run .`. Otherwise, or with `--container`, use the builder images. Go and Rust builder images provide the Laravel CLI and their toolchains; separate LaraKube runtime images define the production runtime contract. The CLI fallback remains pinned and checksum-verified.
3. Keep the Go and Rust runtime contract independent from PHP:
   - run `/app/app` from `/app` as a non-root runtime user;
   - listen on port `8000` and probe `/up`;
   - keep `public/` and `storage/` in `/app`; Rust also carries `resources/`;
   - run migrations with `./app migrate --force`;
   - create queue workers and scheduler CronJobs only when `--queues` and `--scheduler` are selected.
4. Support PostgreSQL, MySQL, and SQLite. Go and Rust use `DATABASE_URL`; classify it as a secret through the existing environment-key classifier. SQLite's `file:./storage/database.sqlite` is backed by `/app/storage`. Generate an in-project database workload only when the environment does not use Plex Commons or a managed database.
5. Cache, sessions, queues and scheduler locks use the database unless the project chooses Redis, the same default as the Laravel Go/Rust starters and Laravel PHP. Each is its own choice: `--cache=`, `--sessions=`, `--queues=` and `--scheduler=`. `--redis` moves all four to Redis, and `--memcached` moves cache and sessions. Laravel Go/Rust take scheduler locks from the default cache, so `--scheduler=redis` also moves their cache to Redis, but not their sessions. ConfigData::getDriverSelectionVariables() is the only writer of `CACHE_STORE`, `SESSION_DRIVER`, `QUEUE_CONNECTION` and `SCHEDULE_CACHE_DRIVER`; driver enums write only how to reach a service. When Redis is chosen, use Laravel Go/Rust's built-in Redis support. Configure `REDIS_URL`, `REDIS_DB`, and `REDIS_CACHE_DB` for the shared Plex Redis/Valkey service or a self-hosted Redis workload; use one tenant database index for both Go/Rust connections. Do not add a LaraKube-specific Redis client or custom driver.
6. Remove `gin:new`, `axum:new`, and their framework cases in the same CLI release that adds Laravel Go and Laravel Rust. Do not add compatibility migration for old Gin/Axum blueprints.
7. Keep both new frameworks marked beta/unverified until the published images and a live local and cloud walkthrough have been verified.

## Amendment: database is the default

The first version of this ADR made Redis the default cache, session and queue backend for Go and Rust. That differed from both starters and from Laravel PHP, and two writers set `QUEUE_CONNECTION` with different values. Point 5 now makes the database the default, with Redis chosen per use, and a single writer for the backend keys.

## Amendment: local runs from the project folder

`larakube up` used to build and run the production image for Go and Rust, so every edit needed a full image build. Local now works as it does for Laravel PHP:

- The app, queue worker and scheduler run from the mounted project folder in the builder image, using the starter's `dev:server` and `dev:queue` scripts, which rebuild on save. Vite runs beside the app on its own host, with live reload.
- `node_modules`, downloaded packages and compiled files live on volumes in the cluster, so a restart doesn't compile everything again and the developer's own `node_modules` and `target` are untouched.
- Rust links with the `lld` that ships in its toolchain, because linking is most of a rebuild. This sets `RUSTFLAGS`, which overrides `rustflags` in a project's Cargo config. Production images keep the default linker.
- Development pods have no liveness check, because a compile can take minutes.
- A project whose `package.json` lacks those scripts keeps running the built image.
- `preview:up` runs the production image locally.

## Consequences

- PHP's Composer, server, and extension behavior remains isolated from Go and Rust.
- The new targets share Laravel application semantics while keeping their own toolchains, runtime images, and `/app` storage contract.
- Users with old Gin/Axum blueprints must move to `larakube new --go` or `larakube new --rust`; those blueprints are not loadable after the breaking release.
- End-to-end verification depends on the builder and runtime images being published. A passing CLI test suite alone does not change the frameworks' unverified status.
