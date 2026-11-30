# Plan: App Requests & Voting Board (Phase 1 — Voting, Suggestions, Comments & Filament Moderation)

*(Phase 2 — Existing App 1–5 Star Ratings & Reviews with Verified Installer badge + Google `aggregateRating` JSON-LD — will be done separately right after Phase 1.)*

## Context & Branching
- Target repository: `/Users/jsluchavez/Codes/Ideas/laravel-k8s/cloud` (Laravel 13, PHP 8.5, Inertia v3 + React, Filament v5.12, Pest v5, PHPStan level 7).
- **Step 0 — Branch & Plan Archive**:
  1. In `/Users/jsluchavez/Codes/Ideas/laravel-k8s/cloud`, confirm clean `develop` branch, then create and checkout `feat/app-requests-voting`.
  2. Save a copy of this plan to `/Users/jsluchavez/Codes/Ideas/laravel-k8s/cli/plans/active/cloud-app-requests-voting-board.md` (do NOT touch git in `cli/`).

---

## Step 1 — Enum, Migration, Models, Factory & Seeder
- `app/Enums/AppRequestStatus.php`: `Open`, `Planned`, `Building`, `Shipped`, `Declined` with `label()` and `color()`.
- `database/migrations/2026_11_29_000001_create_app_requests_tables.php`: `app_requests`, `app_request_votes`, `app_request_comments`.
- `app/Models/AppRequest.php`, `app/Models/AppRequestVote.php`, `app/Models/AppRequestComment.php`, `database/factories/AppRequestFactory.php`.
- `database/seeders/AppRequestSeeder.php` (12 curated floated ideas for PH students & VAs + Fediverse options, deploy-safe `firstOrCreate`) + register in `database/seeders/DatabaseSeeder.php`.

---

## Step 2 — Routes, Controller, Request Validation & Sitemap
- `routes/web.php`: register `apps/requests`, `apps/requests/suggest`, `POST apps/requests`, `POST/GET apps/requests/{appRequest}/vote`, `POST/DELETE apps/requests/{appRequest}/comments` BEFORE `apps/{slug}`.
- `app/Http/Requests/StoreAppRequest.php` + `app/Http/Controllers/AppRequestController.php`.
- `app/Http/Controllers/SitemapController.php`: include `apps.requests.index`.

---

## Step 3 — Frontend Pages & Navigation Links (Inertia + React)
- `resources/js/pages/apps/requests.tsx`: public voting board, filter bar, upvote toggle, suggest modal, and per-request use-case comments.
- `resources/js/pages/welcome.tsx`: add "Vote on what we add next" CTA next to "Browse all apps".
- `resources/js/pages/apps/index.tsx`: add App Requests callout and zero-search-results hook pre-filling `?q=`.
- `resources/js/components/app-sidebar.tsx`: add "App Requests" under the Apps sidebar group.

---

## Step 4 — Filament Admin Resource, Comments Relation Manager & Dashboard Widget
- `app/Filament/Resources/AppRequestResource.php` (+ Pages + `CommentsRelationManager.php`): `ManageCatalog` permissions, status triage, floated toggle, shipped catalog app linking, duplicate merge preserving unique votes & comments.
- `app/Filament/Widgets/TopAppRequestsWidget.php`: top-voted active requests widget on `/admin`.

---

## Step 5 — Tests & Full Verification
- `tests/Feature/AppRequestsTest.php` and update `tests/Feature/AdminDashboardTest.php`.
- Run Pint, `composer test` (Pint check + PHPStan + full Pest suite), and frontend `npm run check && npm run types:check`.
