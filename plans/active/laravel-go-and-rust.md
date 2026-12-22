# Laravel Go and Laravel Rust replace Gin and Axum; the Laravel CLI replaces `laravel/installer`

**Status:** approved; implementation is in progress. CLI work remains local and unpublished.

**Repos:**
- **cli:** most of the work (framework integration, Dockerfile templates, manifests, tests).
- **larakube-runtime** (new repo, owner creates/publishes): production-grade Go/Rust runtime base images. One repo, separate `go` and `rust` images (same model as `larakube-builder` / ServerSideUp docker-php).
- **larakube-builder** (existing): scaffolding images only (`laravel new` + toolchains + Node + Laravel CLI). Ask the owner before pushing.
- **docs.**
- **larakube-workspace:** only if local development needs it. The owner pushes that repo, never an agent.
- **desktop:** nothing. Its framework list comes from `larakube new:frameworks --json`.

**ADR:** [CLI ADR 0051](../docs/decisions/0051-laravel-go-and-rust.md).

---

## What was released (checked 2026-12-07)

### The Laravel CLI

- **What it is:** one binary, `laravel` (version 0.3.0 at the time of writing).
- **Install:** `curl -fsSL https://laravel.com/install.sh | sh`. It installs to `~/.laravel/bin`.
- **Releases:** https://github.com/laravel/cli-releases/releases, with builds for macOS, Linux (x64, arm64 and musl) and Windows.
- **Commands:**
  - `laravel new <name> [--php|--go|--rust]` creates an app in any of the three languages;
  - `laravel dev` (Go and Rust) starts the app, a queue worker and Vite together;
  - `laravel <command>` runs the app's own console commands.
- **Relation to the old installer:** it replaces Composer's `laravel/installer`, and both install a `laravel` binary. The docs suggest `composer global remove laravel/installer`.

### Laravel Rust (beta, 2026-12-01)

- **Built on:** Axum and Tokio, with the `laravel-rust` crate. Needs Rust 1.99 or newer, Node LTS and Git.
- **Build and run:**
  - build with `cargo build --release` and `npm run build`;
  - the binary is `target/release/<project>`;
  - **views and assets are read from disk**, so `public/`, `resources/views/` and `storage/` (and `bootstrap/ssr/` with SSR) must sit next to the binary, or be found through `APP_BASE_PATH`.

### Laravel Go (beta, 2026-12-02)

- **Built on:** `net/http`. The module is always called `app`. Needs Go 1.27 or newer, Node LTS and Git.
- **Build and run:**
  - build with `npm run build` and `go build -o app .`;
  - **views are compiled into the binary**, but `public/`, `storage/` and `bootstrap/ssr/` must still sit next to it.

### What both share

| | |
|:--|:--|
| Default stack | Inertia, React, TypeScript, Tailwind and Vite Plus. |
| Database | PostgreSQL by default; SQLite and MySQL/MariaDB also work. Set through `DATABASE_URL`. |
| Address and port | `127.0.0.1:8000` by default. Containers need `SERVER_HOST=0.0.0.0` and `SERVER_PORT=8000`. |
| Health check | `/up`. |
| Migrations | `<binary> migrate --force`, run before the new version serves traffic. It takes a database lock, so it's safe to run more than once. |
| Queue worker | `<binary> queue:work`. Laravel Go also has `queue:restart`. |
| Scheduler | `<binary> schedule:run` every minute, plus `schedule:interrupt` after a deploy for tasks that run more often than once a minute. |
| Minimum env | `APP_ENV`, `APP_DEBUG`, `APP_KEY` (`<binary> key:generate --show`), `APP_URL` and `DATABASE_URL`. |

### Both are beta

"Releases before 1.0 may include breaking changes to APIs and configuration." LaraKube marks both frameworks as beta (`ToolMaturity`) and pins the Laravel CLI version.

**Sources:**
- https://laravel.com/blog/introducing-laravel-for-rust
- https://laravel.com/blog/introducing-laravel-for-go
- https://laravel.com/rust/docs/installation and `/rust/docs/deployment`
- https://laravel.com/go/docs/installation and `/go/docs/deployment`
- https://laravel.com/docs/13.x/installation
- https://laravel-news.com/laravel-cli

---

## Where LaraKube stands today

- **Gin and Axum are bare frameworks** (`gin:new`, `axum:new`). They have:
  - `AppFramework::GIN` and `::AXUM`, with about 20 match arms in `app/Enums/AppFramework.php`;
  - Dockerfiles in `resources/views/docker/{gin,axum}.blade.php`;
  - Kubernetes views in `resources/views/k8s/{gin,axum}/`;
  - tests: `GinNewCommandTest`, `AxumNewCommandTest`, and others that mention them;
  - docs entries in `docs/src/data/frameworks.ts`.
- **Both are deployable** (`isDeployable()`), on port 8080 with a health check at `/healthz`. They don't use a database, a queue worker, a scheduler or Plex Commons.
- **`larakube new` (Laravel PHP) runs `laravel new` inside the PHP builder image** (`ghcr.io/luchavez-technologies/larakube-builder`). That image installs `laravel/installer` with Composer (`larakube-builder/images.json`).
  - `BuilderImage::laravelNewScript()` installs it on the spot when no builder image exists.
  - `NewCommand::LARAVEL_NEW_OPTIONS` forwards the installer v5 flags.
- **Desktop reads the framework list from the CLI,** so it needs no change.

---

## Decisions

1. **Laravel Go and Laravel Rust replace Gin and Axum.**
   - **Why:** they are Laravel-shaped, with a database, queues, a scheduler, migrations, Inertia and `/up`. That fits what LaraKube already does for Laravel (Commons database and Redis, workers, scheduler, the migrate step) far better than a bare HTTP router.
   - **Removing Gin and Axum is a breaking change** (ADR 0025): it deletes `gin:new` and `axum:new`, and `.larakube.json` files that name `gin` or `axum` stop loading.
   - The new frameworks and the removal ship **in the same release**, so there is never a version without a Go or Rust option.
2. **Two new frameworks, not a language setting on Laravel.**
   - `AppFramework::LARAVEL_GO = 'laravel-go'` and `LARAVEL_RUST = 'laravel-rust'`, labelled "Laravel Go" and "Laravel Rust".
   - **Why separate:** `LARAVEL` means PHP throughout the code (FPM, Nginx, Octane, Composer, artisan, PHP extensions). Adding a language setting would force a check into every one of those places.
   - Shared Laravel behaviour (workers, scheduler, migrations, Commons) goes behind small methods (`runsQueueWorkers()`, `consoleCommand()`, and so on) instead of `=== LARAVEL` checks.
3. **One command for all three languages, like the Laravel CLI.** `larakube new <name>` asks PHP, Go or Rust, and `--php`, `--go` or `--rust` skip the question. The answer goes straight to `laravel new` with the same flag. There are no `laravel-go:new` or `laravel-rust:new` commands.
4. **The Laravel CLI replaces `laravel/installer` everywhere.**
   - The builder images ship the pinned `laravel` binary, checked against its published SHA-256. They no longer use Composer for it. `statamic/cli` stays.
   - Before pinning, look up the latest release on GitHub. Never guess.
5. **Split builder images from runtime base images (three image jobs).**
   - **Builder/scaffolding images (`larakube-builder`, existing repo):** run `laravel new` and project creation only. Add `go` and `rust` builder images (Go 1.27+ or Rust 1.99+, plus Node LTS, Git and the pinned Laravel CLI). A person doesn't need Go or Rust installed to start a project.
   - **Runtime base images (`larakube-runtime`, new repo, one repo / separate `go` and `rust` images):** the production-grade base your app image `FROM`s, like ServerSideUp is for PHP. This is the contract LaraKube-generated Dockerfiles/manifests rely on (so we don't re-invent users, paths, permissions, signals, dev/prod in every template).
   - **Dev/workspace images:** local `larakube up` on Kiri. Follows the Phase 0 answer and the runtime contract; larakube-workspace changes are owner-push only.
   - The runtime base image is thin and built on a proven upstream base (default: `debian-slim` for both). We do **not** copy PHP-specific SSU complexity (no FPM/Nginx/S6/PHP extensions).

---

## Phases

Each phase ends with a STOP: run the full suite (the commit hook does), report, and wait for the owner.

### Phase 0: try it for real (no feature code)

Run everything in throwaway containers, never on the host. Record each answer under "Phase 0 findings".

1. **Install the latest Laravel CLI** from `laravel/cli-releases`, and record its version and how its checksums are published.
2. **Record `laravel new --help` in full.** Compare it with `NewCommand::LARAVEL_NEW_OPTIONS`. Which installer v5 flags survive? Check the starter kits (`--react`, `--vue`, `--livewire`), `--database`, `--pest`, `--phpunit`, `--git`, `--npm`, `--bun`, `--boost` and so on. Also:
   - how a run without questions works (`--no-interaction`?);
   - whether `--php` produces the same skeleton as installer v5.
3. **Scaffold a Go app and a Rust app** (`laravel new demo --go --no-interaction`, and the same with `--rust`) in images with the needed toolchains. Record:
   - the file tree;
   - the `.env` keys, especially how Redis, the queue, the cache, sessions, mail and storage are set (`REDIS_URL`? S3 keys?);
   - whether scaffolding needs a database or the network;
   - whether `npm install` runs during scaffolding.
4. **Build both for production in containers**, following the official deployment pages. Record:
   - whether Go builds with `CGO_ENABLED=0` on PostgreSQL;
   - the size of the final image;
   - Rust's build time, cold and with a cargo cache.
5. **Run each one against a PostgreSQL container:** `migrate --force`, the web server on `0.0.0.0:8000`, `/up`, `queue:work` and `schedule:run`.
6. **Can `laravel dev` run in a pod?** Check that it binds `0.0.0.0` and can turn off its own Vite. This decides how local development works on Kiri (Phase 2, step 6).
7. **Check for live Gin or Axum projects:** search Desktop's projects database and the owner's cluster, read-only. None are expected. If there are some, stop and ask.
8. **Record how LaraKube hands database credentials to Laravel PHP** (`DB_*` keys, Secret with `valueFrom`, ADR 0018). Laravel Go and Rust read `DATABASE_URL` instead.

**STOP.** Report the findings.

### Phase 1: the Laravel CLI replaces `laravel/installer` for PHP

1. **larakube-builder:**
   - In `images.json` and `php/Dockerfile`, install the pinned `laravel` binary (verified by checksum) instead of `composer global require laravel/installer`.
   - Keep `statamic/cli`.
   - The owner approves the push. The images must be published before the CLI release that uses them.
2. **CLI:**
   - `BuilderImage::laravelNewScript()`: where no builder image exists, download the same pinned binary and check its checksum. No `composer global require`, and no `curl | sh`.
   - `NewCommand::LARAVEL_NEW_OPTIONS` matches what Phase 0 found, and `--php` is always passed.
   - Desktop's New project form follows automatically, through `new:frameworks --json`.
   - **The commit type depends on the flags.** If a flag LaraKube forwarded is gone, the commit is `feat(new)!:` with a `BREAKING CHANGE:` footer naming it. Otherwise it's `feat(new): …`.
3. **Tests:**
   - the builder script installs the pinned binary and checks its checksum;
   - the forwarded flags match the list;
   - `--php` is passed.

**Live check by the owner** after `./build`: `larakube new demo-php` on Kiri, with a React starter kit, then `larakube up`.

**STOP.**

### Phase 2: Laravel Go and Laravel Rust (CLI, builder, runtime images, docs; ADR 0051)

1. **Write CLI ADR 0051,** "Laravel comes in PHP, Go and Rust; the Laravel CLI scaffolds all three": decisions 1–5 plus the runtime-image contract below.
2. **Builder images (`larakube-builder`, scaffolding only):** add `go` and `rust` images, each with its toolchain, Node LTS, Git and the pinned Laravel CLI. Add `BuilderImage::go()` and `::rust()`. Ask the owner before pushing; images must be published before the CLI release that uses them.
3. **Runtime base images (`larakube-runtime`, new repo, owner creates/publishes):** one repo, separate `go` and `rust` images (like `larakube-builder`/ServerSideUp). These are the ServerSideUp-equivalent for Go/Rust and define the contract LaraKube relies on. Defaults (confirmed):
   - **Upstream base:** `debian-slim` for both (safest; Go may gain a distroless variant later since it can build `CGO_ENABLED=0`; Rust stays glibc-friendly by default). Pin by digest; verify exact upstream tags before pinning.
   - **User:** non-root `app` with a fixed UID/GID, with UID/GID remap support for local dev (SSU-style permission behavior). No `www-data`.
   - **Workdir/layout (Go/Rust convention, not PHP):** `/app` workdir. The binary and `public/`, `storage/` live under `/app`; Rust also ships `resources/views/` (Rust reads views from disk) and SSR ships `bootstrap/ssr/` when on.
   - **Runtime:** `ca-certificates` + `tzdata`; logs to stdout/stderr; clean SIGTERM (binary as PID 1, or a tiny init only if needed); defaults `SERVER_HOST=0.0.0.0`, `SERVER_PORT=8000`; healthcheck convention `/up` on 8000.
   - **Targets:** `dev` (toolchain + watch/run for `larakube up`) and slim `runtime` (binary + assets only). Do not bake secrets or env values into images.
4. **`AppFramework`:**
   - add `LARAVEL_GO` and `LARAVEL_RUST`, with label, description and language;
   - port 8000, health check `/up`;
   - workspace runtime `GO` or `RUST`, the detect files (`go.mod` / `Cargo.toml` plus the `laravel` dependency), and `isDeployable()`;
   - a beta flag through `ToolMaturity`.
   - **Shared Laravel behaviour goes behind small methods**, so PHP code paths stay untouched:
     - `consoleBinary()`: `./app` (Go) and the project binary for Rust (confirm the built name in Phase 0);
     - `runsQueueWorkers()`, `runsScheduler()` and `migrateCommand()`.
5. **`larakube new`:**
   - a language question (PHP, Go or Rust), with `--php`, `--go` and `--rust` flags;
   - Go and Rust run `laravel new <name> --go|--rust --no-interaction` in their builder image, then the usual LaraKube steps (blueprint, manifests, Plex join).
   - Until database selection is exposed for Go/Rust creation, omit the database picker and default both frameworks to PostgreSQL. The normal Plex join should demand-bootstrap the `postgres` and `redis` Commons services on a fresh install (unless `--no-plex` is set).
   - Throw `MissingFlagException` when running without questions and no language flag is given (AGENTS.md). Never guess a default.
6. **Production Dockerfile templates (use the runtime base image):**
   - **`docker/laravel-go.blade.php`:**
     1. a Node stage runs `npm ci && npm run build`;
     2. a Go build stage runs `go build -trimpath -o app .` (confirm `CGO_ENABLED` in Phase 0);
     3. the final stage `FROM` the `larakube-runtime` Go runtime image and copies `app`, `public/` and `storage/` (plus `bootstrap/ssr/` when SSR is on) into `/app`, running as the non-root `app` user, with `SERVER_HOST=0.0.0.0` and `SERVER_PORT=8000`.
   - **`docker/laravel-rust.blade.php`:** the same shape.
     - `cargo build --release` uses BuildKit cache mounts for the cargo registry and `target/`.
     - The final image also carries `resources/views/` (Rust reads views from disk) and the release binary.
   - Templates target the runtime contract; they do not re-implement user/permission/signal logic that belongs in the base image.
7. **Kubernetes:** reuse the Laravel PHP shape wherever it exists, rather than copying it.
   - **Web Deployment:** runs the binary; readiness and liveness checks on `/up` (port 8000).
   - **Worker Deployment:** runs `queue:work`.
   - **Scheduler:** uses the same mechanism Laravel PHP uses, running `schedule:run`.
   - **Migrate:** the same migrate step Laravel PHP uses, running `migrate --force`.
   - **`storage/`:** handled as for Laravel PHP, but mounted at the `/app`-based paths defined by the runtime contract.
   - **The database URL:**
     - `DATABASE_URL` is written whole into the app's Secret, built from the Commons or project database credentials, and read with `valueFrom` (ADR 0018). No literal env on the Deployment.
     - Use the scaffold's built-in Redis integration for cache, sessions and queues. Set `REDIS_URL`, `REDIS_DB` and `REDIS_CACHE_DB` for the Commons tenant or self-hosted Valkey instance; never add a Laravel-specific Redis client.
   - **Local development on Kiri** follows the Phase 0 answer:
     - if `laravel dev` works in a pod (binds `0.0.0.0`, Vite controllable), the web pod runs it on the dev/runtime image;
     - otherwise, `go run .` or `cargo run` plus the usual Vite pod.
     - If workspace images need the Laravel CLI or toolchain, prepare the larakube-workspace change and **ask the owner to push it**.
8. **Env keys (ADR 0042):**
   - teach the one classifier about `DATABASE_URL` (secret) and the frameworks' build-time prefixes (`VITE_*`) through `AppFramework::publicEnvPrefixes()`;
   - no new rule lists;
   - `APP_KEY` is generated the way Laravel PHP's is, as a `base64:` key of 32 random bytes.
9. **Docs:**
   - add Laravel Go and Laravel Rust to `docs/src/data/frameworks.ts` with status `unverified`, and write their pages from the code (use the NestJS page as the template);
   - update the "Frameworks and Scaffolding" table in Outline.
10. **Tests:**
   - `larakube new --go` and `--rust` run the right builder command;
   - running without questions and without a language flag throws;
   - manifests have the web, worker, scheduler and migrate parts, `/up` and port 8000;
   - `DATABASE_URL` is in the Secret, never as a literal env value;
   - the Dockerfiles render against the runtime contract (`/app`, non-root `app` user, port 8000, `SERVER_HOST`/`SERVER_PORT`);
   - the classifier marks `DATABASE_URL` as a secret.

**Live check by the owner** after `./build`, for each language:
1. `larakube new demo-go --go`, then `larakube up` on Kiri: the page loads, a queued job runs, a scheduled task runs.
2. Deploy it to a server with `cloud:deploy`: migrations run, `/up` is green, and the worker and scheduler are running.

The docs status changes to `verified` only after this passes.

**STOP.** Don't release yet: Phase 3 ships in the same release.

### Phase 3: remove Gin and Axum (same release as Phase 2)

1. **Delete, in one change:**
   - `app/Commands/Gin/` and `app/Commands/Axum/`;
   - `AppFramework::GIN` and `::AXUM`, with every match arm;
   - `resources/views/docker/{gin,axum}.blade.php` and `resources/views/k8s/{gin,axum}/`;
   - mentions in `DatabaseDriver`, `ServerStack`, `EnvKeyClassifier` and the ignore template.
2. **Keep `WorkspaceRuntime::GO` and `::RUST`;** the new frameworks and dev boxes use them.
3. **Tests:**
   - delete `GinNewCommandTest` and `AxumNewCommandTest`;
   - in other tests, change the Gin or Axum cases to Laravel Go or Laravel Rust where the case still matters, and drop them where it doesn't;
   - list each deleted or changed test in the commit message.
4. **Docs:**
   - remove the Gin and Axum entries and pages;
   - redirect their URLs to the Laravel Go and Laravel Rust pages;
   - remove the Gin and Axum icons if nothing else uses them.
5. **Commit:** `feat(frameworks)!: replace Gin and Axum with Laravel Go and Laravel Rust`, with a `BREAKING CHANGE:` footer:
   - `gin:new` and `axum:new` are removed;
   - `.larakube.json` files with `"framework": "gin"` or `"axum"` no longer load;
   - use `larakube new --go` or `--rust`.
   - Per the pre-release rule, no migration code for old projects.
6. **Release order:**
   1. builder images (Phase 1 and 2);
   2. the CLI release with Phases 1–3;
   3. docs.

**Verification:** `grep -rn "gin\|axum" -i app resources config tests` finds nothing about these frameworks (vendor names like Windmill's are fine). The full suite passes. `larakube new:frameworks --json` lists Laravel, Laravel Go and Laravel Rust, and neither Gin nor Axum.

**STOP.**

---

## Rules

- **Run the whole suite before saying anything is done.** The commit hook runs it. Never use `--no-verify`, and never run PHPStan on a subset.
- **One heavy process at a time.** Rust builds count.
- **The owner runs `./build`.**
- **Ask before pushing larakube-builder.** The owner creates/publishes `larakube-runtime`. Never push larakube-workspace.
- **Pin and verify** the Laravel CLI, Go, Rust, Node and upstream base-image digests after checking their latest releases on the web.
- **Never `curl | sh` inside LaraKube's own scripts.** Download the pinned release and check its checksum.
- **Follow Go/Rust conventions for the runtime image** (e.g. `/app` workdir, non-root `app` user) rather than PHP conventions; keep the SSU-style *contract* (stable UID/GID + remap for dev, stdout/stderr, env-driven config, healthcheck, clean signals).
- **Mark both frameworks as beta in the UI and the docs** until Laravel calls them 1.0.
- **Never write real customer or partner names.** Use `example.com`.
- **CLI `develop` needs a pull request.** Check `git status --porcelain` before every commit; other agents edit this repo.

---

## Phase 0 findings

Live container verification is still pending. The builder image publication and Go/Rust runtime images have not been confirmed, so do not mark either framework verified yet.

## Progress

- [ ] Phase 0: try it for real — blocked on published builder/runtime images and owner-run container checks.
- [x] Phase 1: the Laravel CLI replaces `laravel/installer` — local CLI commit `ba788544`; not pushed.
- [ ] Phase 2: Laravel Go and Laravel Rust (ADR 0051) — CLI wiring, manifests, tests, and docs are implemented locally; format, static analysis, and the full CLI suite pass. Live verification remains blocked on published images and owner-run container checks.
- [x] Phase 3: remove Gin and Axum (same release as Phase 2) — CLI commands/templates/tests and docs/catalog entries are removed; the full CLI suite passes.

**Cloud end-to-end check:** proving Laravel Go and Laravel PHP through LaraKube Cloud Projects is planned in `cloud/plans/active/projects-go-and-php.md`.

**Cloud auto-update and the takeover:** Cloud updates on every push only for paid plans; this CLI gets a takeover command so a team's own CI deploys instead. Plan: `cloud/plans/active/auto-update-paid-and-takeover.md`.
