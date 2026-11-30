# Plan: Merge Phase 1 & Build Phase 2 — App Store 1–5 Star Ratings & Reviews

## Step 0 — Merge Phase 1 & Start Phase 2 Branch
1. In `/Users/jsluchavez/Codes/Ideas/laravel-k8s/cloud`:
   - Checkout `develop`, merge `feat/app-requests-voting` into `develop` with `--no-ff` (no push).
   - Create and checkout new branch `feat/app-ratings-and-reviews` from `develop`.
2. Archive a copy of this plan to `/Users/jsluchavez/Codes/Ideas/laravel-k8s/cli/plans/active/cloud-app-ratings-and-reviews.md` (do NOT touch git in `cli/`).

---

## Step 1 — Migration, Model, Factory & CatalogApp Relationship
- `database/migrations/2026_11_29_000002_create_app_reviews_table.php`: `app_reviews` (`id`, `app_id`, `user_id`, `rating`, `title`, `body`, `verified_installer`, `hidden`, `staff_reply`, `staff_replied_at`, unique `['app_id', 'user_id']`).
- `app/Models/AppReview.php` & `database/factories/AppReviewFactory.php`: relations, `scopeVisible()`, `isVerifiedInstaller(User $user, CatalogApp $app)`.
- `app/Models/CatalogApp.php`: add `reviews()` and `visibleReviews()` relationships.

---

## Step 2 — Store Payload, Google `aggregateRating` JSON-LD & Review Controller
- `app/Support/InstallableApps.php`: `storeShow(string $slug, ?User $viewer = null)` loads `visibleReviews`, computes `ratings` (`average`, `count`, `breakdown`), `reviews`, and `my_review`.
- `app/Http/Controllers/AppStoreController.php`: passes `$request->user()` to `storeShow()`, emits `aggregateRating` JSON-LD only when `count > 0`.
- `app/Http/Controllers/AppReviewController.php` + `routes/web.php`: `apps/{slug}/review` (intent), `POST apps/{slug}/reviews`, `DELETE apps/{slug}/reviews`.

---

## Step 3 — Public App Page UI (`StoreAppReviews` + Hero Rating Pill)
- `resources/js/components/store-app-reviews.tsx`: rating summary, 5->1 breakdown bars, Verified installer badges, inline 1-5 star review composer, edit/delete own review, official LaraKube replies.
- `resources/js/pages/apps/show.tsx`: hero rating pill anchor + `<StoreAppReviews />` before Similar apps.

---

## Step 4 — Filament Moderation (`AppReviewResource`)
- `app/Filament/Resources/AppReviewResource.php` + `ListAppReviews` + `EditAppReview`: `ManageCatalog` permissions, rating/verified/unanswered/hidden filters, quick reply modal, hidden toggle, and delete spam.

---

## Step 5 — Tests & Full Verification
- `tests/Feature/AppReviewsTest.php`: JSON-LD omission at 0 vs emission with visible reviews, hidden exclusion, verified installer detection, CRUD/validation, Filament moderation & role checks.
- Run Pint, frontend checks (`deploy/node`), `composer test` (Pint check, PHPStan level 7, full Pest suite), commit on `feat/app-ratings-and-reviews`, and update `walkthrough.md`.
