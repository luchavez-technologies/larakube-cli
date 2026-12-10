# 0051: Laravel applications use PHP, Go, or Rust

**Status:** Accepted

## Context

The Laravel CLI can scaffold Laravel applications in PHP, Go, and Rust. LaraKube already has a PHP-specific path built around Composer, PHP extensions, and ServerSideUp. Treating Go and Rust as variants of that path would spread language checks through PHP-only behavior.

The CLI also had separate Gin and Axum scaffolders. Those produced unrelated Go and Rust services, without Laravel's database URL, migration, queue, and scheduler conventions.

## Decision

1. Represent the three Laravel targets as distinct frameworks: `laravel`, `laravel-go`, and `laravel-rust`. `larakube new --php`, `larakube new --go`, and `larakube new --rust` select the target; headless invocations must specify one.
2. Use the Laravel CLI for project creation. Go and Rust builder images provide the Laravel CLI and their toolchains; separate LaraKube runtime images define the production runtime contract. The CLI fallback remains pinned and checksum-verified.
3. Keep the Go and Rust runtime contract independent from PHP:
   - run `/app/app` from `/app` as a non-root runtime user;
   - listen on port `8000` and probe `/up`;
   - keep `public/` and `storage/` in `/app`; Rust also carries `resources/`;
   - run migrations with `./app migrate --force`;
   - create queue workers and scheduler CronJobs only when `--queues` and `--scheduler` are selected.
4. Support PostgreSQL, MySQL, and SQLite. Go and Rust use `DATABASE_URL`; classify it as a secret through the existing environment-key classifier. SQLite's `file:./storage/database.sqlite` is backed by `/app/storage`. Generate an in-project database workload only when the environment does not use Plex Commons or a managed database.
5. Use Laravel Go/Rust's built-in Redis support for cache, sessions, and queues by default. Configure `REDIS_URL`, `REDIS_DB`, and `REDIS_CACHE_DB` for the shared Plex Redis/Valkey service or a self-hosted Redis workload; use one tenant database index for both Go/Rust connections. Do not add a LaraKube-specific Redis client or custom driver.
6. Remove `gin:new`, `axum:new`, and their framework cases in the same CLI release that adds Laravel Go and Laravel Rust. Do not add compatibility migration for old Gin/Axum blueprints.
7. Keep both new frameworks marked beta/unverified until the published images and a live local and cloud walkthrough have been verified.

## Consequences

- PHP's Composer, server, and extension behavior remains isolated from Go and Rust.
- The new targets share Laravel application semantics while keeping their own toolchains, runtime images, and `/app` storage contract.
- Users with old Gin/Axum blueprints must move to `larakube new --go` or `larakube new --rust`; those blueprints are not loadable after the breaking release.
- End-to-end verification depends on the builder and runtime images being published. A passing CLI test suite alone does not change the frameworks' unverified status.
