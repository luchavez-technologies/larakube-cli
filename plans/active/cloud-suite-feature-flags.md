# Plan: Laravel Pennant Feature Flags & Experimental Symbolism for Suites

**Status:** Implemented

## Goal
Gate and clearly label **Mail**, **Drive**, **Identity (`sso`)**, **Secrets (`openbao`)**, and **Backups** with **Laravel Pennant** feature flags and visual **Experimental** symbolism (`FlaskConical` sidebar badge + top page callout banner) so users understand these suites are under active verification and need further improvement.

## Implementation Steps
1. **Backend (`cloud/`):**
   - Install `laravel/pennant` and publish config + `features` migration.
   - Add `larakube.features.experimental_suites` config toggle (`null` = enabled in `local`/`testing`, disabled by default in `production` unless activated per team via Pennant).
   - Add `featureFlag()` / `isExperimental()` on `SuiteName`, create `App\Support\SuiteFeatures` and `App\Http\Middleware\EnsureSuiteFeatureEnabled`, register in `AppServiceProvider` & `bootstrap/app.php`, gate suite routes in `routes/web.php`, and share `suiteFeatures` in `HandleInertiaRequests`.
2. **Frontend (`cloud/resources/js/`):**
   - Extend `NavItem` and `global.d.ts`, render amber `FlaskConical` indicator on experimental items in `nav-main.tsx`, filter & mark suite items in `app-sidebar.tsx`, and surface a **Feature Preview** link + enabled counter (`x/5`) in `<SidebarFooter>`.
   - Create `components/experimental-banner.tsx` and render it beneath the page header on `mail.tsx`, `drive.tsx`, `sso.tsx`, `openbao.tsx`, and `backups.tsx`.
   - Create self-serve **Feature Preview** page (`/settings/features` via `FeaturePreviewController` + `pages/settings/features.tsx`) so team admins can opt in/out of individual suites or all 5 suites cleanly in production.
3. **Tests & Verification:**
   - Add `cloud/tests/Feature/SuiteFeatureFlagsTest.php`.
   - Run Wayfinder `--with-form`, Pint, PHPStan, full `php artisan test`, and node-pod `npm run check:fix && npm run check && npm run types:check`.
