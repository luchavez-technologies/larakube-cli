# Plan: Merge Phase 2 & Build Reusable Recursive Comments, Subcomments & Reactions

## Step 0 — Merge Phase 2 & Start New Branch
1. In `/Users/jsluchavez/Codes/Ideas/laravel-k8s/cloud`:
   - Checkout `develop`, merge `feat/app-ratings-and-reviews` into `develop` with `--no-ff` (no push).
   - Create and checkout new branch `feat/recursive-comments-and-reactions` from `develop`.
2. Archive a copy of this plan to `/Users/jsluchavez/Codes/Ideas/laravel-k8s/cli/plans/active/cloud-recursive-comments-and-reactions.md` (do NOT touch git in `cli/`).

---

## Step 1 — Unified Polymorphic Tables, Enum, Models & `HasComments` Trait
- `app/Enums/CommentReactionType.php`: `thumbs_up` (`👍`), `heart` (`❤️`), `fire` (`🔥`), `rocket` (`🚀`), `eyes` (`👀`).
- `database/migrations/2026_11_29_000003_create_comments_and_reactions_tables.php`: `comments` (ULID, polymorphic, nullable self-FK `parent_id`), `comment_reactions` (unique `[comment_id, user_id, reaction]`), migrating any existing `app_request_comments` rows cleanly before dropping the old table.
- `app/Models/Comment.php`, `app/Models/CommentReaction.php`, `app/Concerns/HasComments.php`, `database/factories/CommentFactory.php`.
- Update `AppRequest`, `CatalogApp`, `AppServiceProvider`, and delete obsolete `AppRequestComment`.

---

## Step 2 — Unified Comment Controller, Routes & Store/Request Payloads
- `app/Http/Controllers/CommentController.php` + `routes/web.php`: `POST comments`, `DELETE comments/{comment}`, `POST comments/{comment}/reactions`.
- Update `AppRequestController.php` & `InstallableApps.php` to return recursive `comments` trees + `reactionPalette` / `reaction_palette`.

---

## Step 3 — Reusable Recursive React `<CommentThread />` + Integration
- `resources/js/components/comment-thread.tsx`: recursive `<CommentItem />` with capped visual nesting (`MAX_VISUAL_DEPTH = 4` + `"↳ Replying to ..."` indicator), collapsible subtrees, emoji reaction pills & picker, inline reply composer, and own-comment delete.
- Integrate into `resources/js/pages/apps/requests.tsx` and `resources/js/pages/apps/show.tsx` (`id="discussion"`).

---

## Step 4 — Filament Central Comment Moderation (`CommentResource`)
- `app/Filament/Resources/CommentResource.php` + `Pages/ListComments.php` (`ManageCatalog`).
- Update `AppRequestResource/RelationManagers/CommentsRelationManager.php`.

---

## Step 5 — Tests & Full Verification
- `tests/Feature/CommentsTest.php` + `tests/Feature/AppRequestsTest.php`: 4-level recursion on both `AppRequest` and `CatalogApp`, cross-model `parent_id` guard, emoji reactions, hidden subtree exclusion, cascading delete, `mergeInto()`, Filament moderation.
- Pint + `deploy/node` `vp check` + `tsc` + `composer test`.
