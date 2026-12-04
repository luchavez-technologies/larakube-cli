# Server Apps: Ratings, Reviews & Discussion Integration Plan

## Goal
Bring LaraKube Cloud's existing App Store community system (`AppReview` star ratings/reviews + `Comment` recursive threaded discussions and emoji reactions) directly into the authenticated **Server Apps** page (`/servers/{server}/apps`), so server operators can read feedback, rate apps they run (automatically earning the **Verified installer** badge), and participate in discussions without leaving their server dashboard.

## Agreed UX Design (from `/grill-me`)
1. **In-Page Slide-Over Drawer (Primary Surface)**: Every non-Plex app card gets compact rating & discussion triggers that open a right-side `<Sheet>` (`AppCommunityDrawer`) right on `/servers/{server}/apps` — zero context switching, with an external link to the public `/apps/{slug}` listing.
2. **Card Footer-Left + `ManageAppDrawer` Integration**:
   - On every non-Plex `AppCard`, the bottom row becomes split (`justify-between`):
     - **Left**: clickable **Star rating** trigger (`★ 4.8 (12)` when rated, subtle `★ Rate` when unrated, with a highlight/tooltip when the current user has already rated) + clickable **Discussion** trigger (`💬 5` when comments exist, subtle `💬 Discuss` when none).
     - **Right**: existing `Credentials`, `Manage`, or `Install` buttons untouched.
   - Clicking `★` opens `AppCommunityDrawer` directly on the **Reviews** tab; clicking `💬` opens it directly on the **Discussion** tab.
   - **Plex Commons (`slug === 'plex'`) is excluded** (it is server infrastructure, has `store_url = null`, and is not a public App Store app).
3. **Tabbed Drawer Layout (`Reviews` | `Discussion`)**:
   - **Pinned header**: App logo, name, compact rating summary pill, green `Verified installer` badge (when the viewer or their team has the app installed), and an `"Open store page"` button (`ExternalLink` icon).
   - **Pinned tabs**: `Reviews ({count})` | `Discussion ({count})`.
   - **Reviews tab**: Rating breakdown (5★ → 1★), `Write a review` / `Edit your review` toggle + inline composer (1–5 stars, optional headline, optional body, delete own review), and review list (with `Verified installer` badge, `You` pill, and LaraKube staff replies).
   - **Discussion tab**: Full dashboard-themed recursive `CommentThread` (nested replies up to 4 levels deep, emoji reactions + reaction palette popover, collapsible subtrees, `LaraKube` staff badge, delete own comments, and root comment composer).
4. **Clean Filter Bar + `ManageAppDrawer` Review Nudge**:
   - Keep `/servers/{server}/apps` search, tabs (`All Apps` / `Explore` / `Installed`), and category chips uncluttered (no new sort dropdown).
   - Inside `ManageAppDrawer` (for non-Plex apps):
     - Add a **`Reviews & Feedback`** action button (`MessageSquare` icon) in the `Actions` list.
     - For `installed` apps the viewer has **not** rated yet (`my_rating === null`), show a subtle inline **"Rate {App}"** quick-star card (clicking star `1..5` closes `ManageAppDrawer` and opens `AppCommunityDrawer` on the `Reviews` tab with the composer pre-opened at that star count).
     - If the viewer **has** already rated, show a compact `"Your rating: ★ {n}/5 · Edit"` row opening the edit composer.

## Implementation Steps
1. **Persist Plan Copy**: Save in `cli/plans/active/server-apps-community-feedback.md`.
2. **Backend — Card Aggregates & Community Payload (`InstallableApps.php`, `ServerController.php`)**:
   - Update `InstallableApps::cards(iterable $apps, ?User $viewer = null)` to run 3 batched queries for visible `AppReview` stats, visible `Comment` counts, and viewer's own ratings (`my_rating`), attaching `'community'` (`null` for `plex`).
   - Add `InstallableApps::communityPayload(string $slug, User $viewer): ?array`.
   - Pass `$user` in `ServerController::apps()`.
3. **Backend — Endpoints (`AppCommunityController.php`, `AppReviewController.php`, `CommentController.php`, `web.php`, `AppServiceProvider.php`)**:
   - Add `GET apps/{slug}/community` (`apps.community.show`) under `auth`.
   - Add `$request->expectsJson()` JSON payload responses to `AppReviewController` (`store`, `destroy`) and `CommentController` (`store`, `destroy`, `toggleReaction`) while preserving browser redirects.
   - Ensure `StoreCache` flushes cleanly on reaction toggles as well as reviews/comments.
4. **Frontend — `AppCommunityDrawer` (`cloud/resources/js/components/app-community-drawer.tsx`)**:
   - Dashboard-native `<Sheet>` with lazy fetch + skeleton/error states, tabbed Reviews & Discussion views, inline review composer, recursive comment thread & emoji reaction palette.
5. **Frontend — Wire `AppCard`, `ServerAppsSection`, and `ManageAppDrawer`**:
   - Split card footer with Reviews & Discussion pills on left.
   - Instant optimistic/returned summary override state + background `router.reload({ only: ['catalog'] })`.
   - `ManageAppDrawer` quick-star review nudge + `Reviews & Feedback` button.
6. **Tests & Full Verification**:
   - `cloud/tests/Feature/ServerAppsCommunityTest.php`
   - Full `composer lint`, `composer types:check`, `php artisan test`, and node-pod `npm run check:fix && npm run check && npm run types:check`.
