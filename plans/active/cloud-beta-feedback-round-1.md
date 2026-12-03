# Cloud beta feedback, round 1

Status: planned, not started. Source: beta testers' comments (13 items). Paths are under `cloud/` unless prefixed.

## Batch A: quick fixes (one commit each, under an hour each)

### 4. Remove "ADR 0038" from the UI
Three user-visible strings:
- `resources/js/pages/servers/connect.tsx:182` "…under ADR 0038 least-privilege access."
- `connect.tsx:429` "Grant install access (ADR 0038)"
- `servers/show.tsx:818` "Cloud access (ADR 0038)"

Rewrite them in plain words, for example "Grant install access" and "Cloud access", following the product-audience rule that Cloud is for non-developers first. Code comments that name ADRs stay. Guard against a repeat with a Pest arch-style test or a small check that fails when a `.tsx` string literal or JSX text matches `/ADR \d{4}/`.

### 11. Landing page navigation should use in-page anchors
`layouts/public-layout.tsx:46-52`: on the home page, the Apps and Pricing nav links point to `#apps` and `#pricing`. Both sections exist (`welcome.tsx:890` and `:1045`). On other pages they keep `/apps` and `/pricing`, using the existing `anchor()` helper the other nav links already go through. Add smooth scroll, with scroll-margin to clear the sticky header.

### 1. The server picker remembers the last server
Today nothing is stored. The picker reads the URL (`components/server-picker.tsx:42-75`), and the sidebar falls back to the first ready server (`app-sidebar.tsx:67-72`).
- Add a `last_server_id` column on `users`, set when a `/servers/{id}/…` page is visited (a middleware, or the existing controllers), and scoped per team by checking that the server belongs to the current team.
- `HandleInertiaRequests` shares it, and the sidebar and picker prefer it over the first-ready fallback.
- A database column rather than localStorage, so it follows the person across devices.

### 13. A subdomain already in use errors out early
Today `InstallServerAppRequest:86-87` rejects a host used by another app on the same server, but only on submit. The unique key is `(server_id, app, host)` (migration `2026_11_28_000004`).
- Widen the rule: a host taken by any app on any server of the same team is an error, naming the app and server. The same app, host and server still counts as a reinstall.
- Add a live check: `GET servers/{server}/apps/host-available?host=` (throttled), called with a debounce from `components/host-picker.tsx`, with an inline red message and the Install button disabled.
- Optional, phase 2: a DNS lookup that warns when the name already resolves somewhere else.

### 5. Randomizers for app hosts and server names
- A server name placeholder and default: `{team-slug}-{yyyymmdd}`, plus `-2` and so on when that name is taken in the team. It's validated by the existing regex and the 63-character limit (`ServerAttachController:54-70`). Used in `servers/create.tsx` (~196) and `servers/connect.tsx`.
- A dice button (`Dices` icon) beside the host picker that fills `{app}-{4 random lowercase alphanumerics}` under the chosen domain. It runs through #13's check before it's accepted.
- One `App\Support\NameGenerator` on the server side and one `lib/name-generator.ts` on the front end. The rule lives in one place, and the front end only proposes.

## Batch B: small features

### 2. Restart a server (like Desktop)
Desktop's version: `desktop/app/Http/Controllers/ServerController.php:658-678` runs `cloud:restart --stack={server} --force` (only for VPS servers LaraKube created, with status `ready`), and `RestartServerDialog` provides the UI.
- In Cloud: add a `RestartServer` OperationType, `ProvisioningEngine::restart()`, which runs `cloud:restart` through the runner (check that the runner's allowlist has the verb; add it if not), `ServerPolicy::restart`, a route, and a "Restart server" button (`RotateCw`) with a confirmation dialog on `servers/show.tsx`. Only for created VPS servers, as in Desktop. Attached and managed clusters get a disabled button with a reason.

### 6. Suggest a new category on app requests
Today the category is a fixed `<select>` checked against `InstallableApps::CATEGORIES` (`pages/apps/requests.tsx:461-480`, `AppRequestController:192-200`).
- Add a last option, "Something else…", which reveals a text field (max 40 characters) stored in `app_requests.suggested_category`. The existing `category` column stays limited to the known list.
- Filament shows the suggested category, and an admin can turn it into a real category. Making categories a database model is a separate decision; keep the constant until then.

### 8. Share buttons on apps and app requests
`apps/show.tsx` and the request detail on `apps/requests.tsx` have none.
- One `ShareMenu` component (`Share2` icon). It uses `navigator.share` where the browser has it; otherwise it offers copy link, X, Facebook, LinkedIn and Reddit share URLs (plain intent URLs, so no SDKs or trackers).
- Make sure each page's Open Graph tags (title, description, image) are good enough for the preview. Check `og:image` on the app page.

### 10. Password reset on the Mail and SSO pages
- **Mail:** `ServerMailController::resetPassword` (:135-158). A blank password dispatches the `reset-password` operation, but the generated password never reaches the person. Trace how the operation's result feeds the "Reveal and copy" panel (`mail.tsx:393`). The fix is likely that the operation result handler stores the generated password, once, in the same reveal-then-forget slot that mailbox creation uses, and `mail.tsx` opens the reveal dialog when the operation finishes (it already listens through `useEcho`).
- **SSO:** add `servers.sso.users.password` to `ServerSsoController` plus a CLI verb, if `sso:` has no password reset yet (check the CLI). Use the same reveal-once UI. When Mail is wired to SSO, show "Password is managed by SSO" on the mailbox row and link to the SSO user, rather than offering a Mail reset that SSO would override.

## Batch C: larger

### 3. Show which Google Cloud permissions were used
The roles live in `app/Support/CloudShellSetup.php:14-22`: compute.instanceAdmin.v1, compute.networkAdmin, compute.securityAdmin, iam.serviceAccountUser and serviceusage.serviceUsageConsumer, plus the four APIs and `iam.serviceAccountTokenCreator` for the platform service account.
- Make `CloudShellSetup::ROLES` / `SERVICES` the only source. Check whether `credentials/index.tsx` (~486-533, 617-623, 742) and `google-billing.tsx` type the list by hand, and if so share it as a prop.
- On the server page, a "Google Cloud access" card for servers created on GCP shows the project, the service account e-mail, each role with one line on why it's needed, the APIs enabled, and a link to the project's IAM page in the Console.
- In the server's operation log, record "used service account X with roles Y" as a step, so the record exists per server.

### 9. Caching and real-time updates for comments and feedback
Today comments are eager-loaded on every request (`AppRequestController:54-56`) with no cache, and nothing broadcasts. Reverb and Echo are already set up (`app.tsx:8-11`, `routes/channels.php`).
- **Cache:** cache the assembled comment tree for each commentable, using the versioned-key pattern from `StoreCache` (bump the version on comment, reaction or moderation save and delete), with a TTL of 600 seconds. Per-viewer data, such as "my reaction", is merged after the cache.
- **Real time:** add a `CommentsChanged` event on the public channel `comments.{type}.{id}` (for public pages) and broadcast it on store, destroy, reaction and moderation. The front end uses `useEchoPublic` and calls `router.reload({ only: ['comments'] })`, so there is no client-side merge logic.
- Do the same for reviews (`AppReviewController`).
- **Staging and production:** `BROADCAST_CONNECTION=reverb` and a Reverb deployment must be live. Check the deploy blueprint; this is an infrastructure step for the user.

### 7. Attach an existing server that isn't a LaraKube server, like Desktop
Cloud already has a pasted kubeconfig (`ServerAttachController::storeKubeconfig`) and the CLI token path (`cloud:attach`). Desktop adds a kubeconfig file picker and discovery of existing contexts (`desktop/app/Services/LaraKube/KubeconfigDiscovery.php`), and an install-access grant (`ClusterAccessController`).
- Cloud gains a kubeconfig file upload (beside paste) and, when a kubeconfig holds several contexts, a context picker. Only the chosen context is kept.
- A plain VPS with no Kubernetes is the real "non-LaraKube server" case. It needs `cloud:init` over SSH (the runner already allows `cloud:init` for existing servers, per runner commit `efffc8d`). Add a third tab to `connect.tsx`, "A server with only SSH", that takes the IP address, SSH user and a key generated by Cloud, and runs `cloud:init` as an operation.
- First, compare Desktop's install-access flow with Cloud's `with_installer` side by side (not done yet).

### 12. Upgrading from Pro to Scale in the same period: DONE (Cloud `2458836`)
Shipped as the credit for unused days below, with two changes: credit beyond the new price lengthens the new period instead of being lost, and a remainder under ₱20 is waived. Moving down a plan is refused until the period ends; there's no scheduled downgrade yet.

Today `ReconcileBillingPayment.php:60-100` overwrites Pro with Scale starting now, and the remaining Pro days are lost.
- **Proposed (decision pending):** credit for unused days.
  - The upgrade price is the Scale price minus Pro price × (days left ÷ days in the period), rounded down to whole pesos and never below zero.
  - Scale starts a new full period today.
  - No refunds. QRPh refunds are manual, and moving Scale to next month would leave them paying for Scale while still on Pro.
- **Implementation:**
  - `BillingController` checkout computes the credit when the team's active plan is a lower tier, and shows it on the checkout ("Pro credit −₱X").
  - The checkout stores `credit_amount` and `credited_subscription_period` on `BillingPayment`.
  - Reconcile writes an audit `PaymentEvent`.
- **Downgrades** (Scale to Pro) take effect at the end of the period (stacked), with no credit.
- **Discount codes** apply after the credit.

## Order
A (4, 11, 1, 13, 5), then B (2, 10, 6, 8), then C (3, 9, 7). Item 12 is done. Each item ships with feature tests; the Cloud hook runs the full suite.

## Pricing change: DONE (Cloud `605d98a`)
Free / Solo ₱199 / Team ₱499 / Business (quoted on request). Pro became Team and Scale became Business in place. The "Talk to us" form at `/contact-sales` saves the inquiry (Filament: Billing > Business inquiries) and emails `BILLING_SALES_EMAIL`. The footer has a Community column with the social pages.

Follow-ups:
- **Enforce plan limits.** `limits.servers` and `limits.team_seats` are shown but nothing checks them yet (`TeamEntitlements` says "upcoming paywall enforcement"). Gate server create/attach and team invitations, and decide what happens to a team already over its limit when it moves down a plan: keep what it has, block adding more.
- **Invite banner contrast.** The referral banner's green title is almost invisible on its green background in dark mode.
- **Referral code in the discount box.** `/pricing?ref=CODE` puts the referral code in the discount field, which rejects it with "not found". Either accept referral codes there or keep them out of the field.
- **Contact chat box (later).** A floating "Contact us" chat on public pages; any admin answers from Filament, with replies emailed back when the visitor has left. Start from the `SalesInquiry` pattern: a conversation model plus messages, Reverb for live replies (already configured), and a Filament inbox. Check whether an open-source widget fits before building one, e.g. Chatwoot, which LaraKube could run as an app.
