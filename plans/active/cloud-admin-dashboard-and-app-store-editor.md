# Plan: LaraKube Cloud Admin Dashboard & App Store Editor (with Spatie WebP Media Library)

## Context & Branching
- Target repository: `/Users/jsluchavez/Codes/Ideas/laravel-k8s/cloud` (Laravel 13, PHP 8.5, Filament v5.12, Pest v5, PHPStan level 7).
- **Step 0 — Branch & Plan Archive**:
  1. In `/Users/jsluchavez/Codes/Ideas/laravel-k8s/cloud`, confirm clean working tree on `develop`, then create and checkout a new branch `feat/admin-dashboard-and-app-store`.
  2. Save a copy of this plan to `/Users/jsluchavez/Codes/Ideas/laravel-k8s/cli/plans/active/cloud-admin-dashboard-and-app-store-editor.md` per workspace `AGENTS.md` rules (do NOT commit or touch git in `cli/`).

---

## Step 1 — Install & Configure Spatie Media Library + Filament v5 Plugin
1. In `/Users/jsluchavez/Codes/Ideas/laravel-k8s/cloud`, install the official Filament v5 Spatie Media Library plugin:
   ```bash
   composer require filament/spatie-laravel-media-library-plugin:"^5.0"
   ```
2. Publish Spatie Media Library migrations and config:
   ```bash
   php artisan vendor:publish --provider="Spatie\MediaLibrary\MediaLibraryServiceProvider" --tag="medialibrary-migrations" --no-interaction
   php artisan vendor:publish --provider="Spatie\MediaLibrary\MediaLibraryServiceProvider" --tag="medialibrary-config" --no-interaction
   ```
3. **CRITICAL ULID compatibility fix in the published `*_create_media_table.php` migration**:
   - `AppMedia` and `CatalogApp` use `HasUlids` (`string` ULIDs), while `User` and `Team` use integer IDs.
   - Replace `$table->morphs('model');` with `$table->string('model_type'); $table->string('model_id'); $table->index(['model_type', 'model_id']);`.
4. Update `config/media-library.php`:
   - `'disk_name' => env('MEDIA_DISK', env('FILESYSTEM_DISK', 'local')),`
   - `'image_driver' => env('IMAGE_DRIVER', 'gd'),`

---

## Step 2 — Database Migration, Models, Seeder & Store Support
- `database/migrations/2026_11_28_000005_add_replaces_to_apps_table.php`: add nullable JSON column `replaces` after `tagline` on `apps`.
- `app/Models/AppMedia.php`: implement `HasMedia`, `InteractsWithMedia`, `screenshot` collection (`singleFile()`, `useDisk(...)`), `webp` + `thumb` non-queued WebP conversions, `extractYoutubeId()`, `url()`, `thumbnailUrl()`, `externalUrl()`.
- `app/Models/CatalogApp.php`: add `replaces` fillable + array cast + `effectiveReplaces()`.
- `app/Support/InstallableApps.php`: eager-load `media.media`, use `effectiveReplaces()` in `storeShow()`, `storeCard()`, and `storeBrowse()`.
- `database/seeders/CatalogAppSeeder.php`: protect admin edits across repeated deploys while keeping `install_prefix` and `install_options` synced and backfilling `tagline`/`replaces`/tags only when empty/null.

---

## Step 3 — Upgrade App Store Editor & Public Light-Mode Fix
- `app/Filament/Resources/CatalogAppResource.php`: structured `Section` form (`Listing & Copy` with `MarkdownEditor`, `category`, `category_tags`, `replaces` `TagsInput`; `Upstream & Links`; `Storefront & Merchandising`), eager-loaded media counts (`videos_count`, `screenshots_count`, `has_about`), missing-content filters, and `View page` action.
- `app/Filament/Resources/CatalogAppResource/Pages/EditCatalogApp.php`: hydrate/sync `category_tags` and add `View store page` header action.
- `app/Filament/Resources/CatalogAppResource/RelationManagers/MediaRelationManager.php`: `SpatieMediaLibraryFileUpload` (auto WebP), YouTube URL/ID auto-extraction, `Bulk upload screenshots` action, 16:9 thumbnail `ImageColumn`, and `Open` link action.
- `resources/js/pages/apps/show.tsx`: replace `text-white` Markdown typography overrides with `text-pub-ink`.

---

## Step 4 — Build the Permission-Gated Admin Dashboard (`/admin`)
- `app/Providers/Filament/AdminPanelProvider.php`: remove `AccountWidget` and `FilamentInfoWidget`.
- `app/Filament/Widgets/PlatformStatsWidget.php`: permission-gated KPI stats (`Servers`, `Operations (24h)`, `Installed Apps`, `App Store Ready`, `Accounts`).
- `app/Filament/Widgets/AppStoreReadinessWidget.php`: App Store content queue table (`ManageCatalog`) with `needs_content` default filter and quick edit/view actions.
- `app/Filament/Widgets/OperationsActivityChart.php`: Succeeded vs. Failed operations chart (`ViewOperations`).
- `app/Filament/Widgets/TopInstalledAppsChart.php`: Top installed apps chart (`ViewServers`).
- `app/Filament/Widgets/AttentionOperationsWidget.php`: Live & failed operations triage table (`ViewOperations`).
- `app/Filament/Widgets/StaffAccessNoticeWidget.php` + Blade view: clean fallback for `Staff` / `Billing` roles.

---

## Step 5 — Tests & Full Verification
- `tests/Feature/AdminDashboardTest.php`, `tests/Feature/AdminAppStoreTest.php`, `tests/Feature/AppStorePagesTest.php`.
- Run `vendor/bin/pint`, `composer types:check`, `php artisan test`, `npm run check && npm run types:check`, and commit on `feat/admin-dashboard-and-app-store`.
