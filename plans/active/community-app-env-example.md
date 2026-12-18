# Community apps: settings from `.env.example`

**Status:** steps 1 and 3 built in the LaraKube CLI; step 2 (Cloud) in progress. Follows [ADR 0042](../../docs/decisions/0042-one-classifier-for-environment-keys.md): every key is sorted by `EnvKeyClassifier`; this plan adds no rule list of its own.

## Why
`cloud:app:package` gives a community app only fixed defaults (`APP_ENV=production`, the drivers). The app's own keys in `.env.example`, such as `BLOG_TITLE` or `STRIPE_SECRET`, never reach an install. The app starts without them, and people can't see or change them.

## What already exists
- Cloud's repo snapshot already includes `.env.example` (`GitHubRepositories::SNAPSHOT_FILES`), so the runner has it with no Cloud change.
- `EnvKeyClassifier` answers owner (`managed`/`app`) and `secret` per key, and `env:mark` overrides in `.larakube.json` apply.
- The app format already has every place a key can go (`docs/apps/app-yaml.md`):
  - `env`: fixed defaults (Layer 1);
  - `settings`: defaults people may change after install, each with a label (Layer 1, shown in Cloud and Desktop);
  - `secrets`: values generated at install (`random_string`);
  - `inputs`: values asked at install.

## Where each key goes

| `.env.example` key | Goes to | Example |
|---|---|---|
| Managed: classifier `managed`, or wired by the package (DB, Redis, S3, mail, `APP_KEY`, `APP_URL`, `SERVER_*`) | dropped; the package already wires it | `DB_HOST`, `MAIL_HOST` |
| App setting with a value, publisher marks it changeable | `settings`, with the publisher's label | `BLOG_TITLE="My blog"` |
| App setting with a value, not marked | `env` (fixed default) | `LOG_CHANNEL=stderr` |
| App setting with no value | left out; it's listed in the review so staff see it | `SENTRY_DSN=` |
| App secret, publisher marks "generate" | `secrets` as `random_string` (length from the publisher, default 32) | `WEBHOOK_SIGNING_KEY` |
| App secret, publisher marks "ask at install" | a required `secret` input delivered into the custom env Secret (see step 3) | `STRIPE_SECRET` |
| App secret, unmarked | left out, with a warning in the package result | |

An example value is never copied for a secret: `.env.example` values are placeholders.

## Steps

### 1. The LaraKube CLI reads `.env.example` (`cloud:app:package`)
- `AppPackage` gets the snapshot's `.env.example`, parses it with the existing dotenv reader, and sorts each key with `EnvKeyClassifier` built for `ConfigData::PUBLISH_ENVIRONMENT`.
- The publisher's choices come in `release.json` as `env: {KEY: {as: "setting"|"fixed"|"generate"|"ask", label?: string, help?: string, length?: int}}`. Keys not named use the table's defaults.
- The result JSON gains `env_report: [{key, went_to, reason}]`, so Cloud can show the publisher and staff what happened to each key.
- Tests in `tests/Feature/CloudAppPackageCommandTest.php`: one per row of the table; a managed key never appears in `env` or `settings`; a secret's example value never appears anywhere; the output still passes `AppSchema` community validation.

### 2. Cloud asks the publisher (Add to store)
- The "Add vX to the store" form lists the keys from the latest snapshot's `.env.example`, grouped as the classifier would sort them, with the defaults preselected. The publisher picks changeable/fixed for settings, generate/ask for secrets, and gives labels.
- The choices are saved in `repo_setups.listing.env` and sent in `release.json`, so the next version starts from them.
- Staff see `env_report` on the release page next to the notes.

### 3. Asked-at-install secrets
- Today a `secret` input is rendered as `${input:key}` text into the manifests, which is wrong for a secret. Add `inputs[].env: KEY` to the format: the installer stores the answer in the app's custom env Secret (Layer 2, mirrored to OpenBao), the same path as `--env-secret`, and never renders it into a manifest.
- Left for later: `AppSchema` (the `larakube/app-schema` package) refusing an `env` input used as `${input:…}`. The packager never writes one.
- The Cloud install sheet and the LaraKube Desktop install prompt already render `secret` inputs; they send the answer as a custom env secret.

### 4. Runner
No new verb. `cloud:app:package` is already on the allow-list.

## Open questions
- Should keys with no value and no secret look be asked at install as plain inputs, instead of left out? Default: left out, listed in `env_report`.
- Laravel PHP apps (not yet packaged) have far more `.env.example` keys; the defaults in the table are written so they work for them too.

## Done means
- Full LaraKube CLI suite and full Cloud suite pass.
- Packaging `luchtech/laravel-rust-test` with one setting marked changeable gives an app whose setting shows in Cloud's app settings after install, on production (the user's test server).

## Keys the app needs to run

The publisher marks each key the app can't start without ("Needed to run"). Packaging refuses a needed key that is left out, or that is fixed or a setting with no value in `.env.example`, so the publisher has to fill `.env.example` in or ask for the value at install. An asked key is a required input only when marked needed; Cloud's install form shows it up front and refuses an install that leaves it empty.
