# 0060. Live apps change only through a new signed release

- **Status:** Accepted
- **Deciders:** James Carlo Luchavez

## Context

An app package's `version` was the version of the app it runs: n8n's package was `2.47.7` because it runs n8n
2.47.7. A change to the package alone, such as listing n8n's SQLite database for backups, had no version to
ship under until n8n itself moved, which invites changing a live app some other way.

There were two other ways:

- `app:install --path` and `app:update --path` deploy a package from a folder. It was never released, signed
  or recorded, and the commands accepted any cluster, production included.
- A package in LaraKube Cloud's catalog could change without a new `version`, and no check noticed. Cloud seeds
  a release only for a version it hasn't seen, so the change silently went nowhere.

## Decision

Once an app package is published, every change to it, packaging-only ones included, ships as a new signed
release, and reaches installed apps through `app:update` (or LaraKube Cloud's update, which runs it).

1. **Two versions.** `version` is the package's own semver, bumped on every change. `app_version` (app-schema
   v0.8.0) is the version of the app it runs, the one people see. Without `app_version`, the package version
   is shown, as before. `${app.version}` in manifests stays the package version: its users want a new value on
   every release (a Job name, a config-restart label).
2. **Catalog packages start again at `1.0.0`,** with their old number moved to `app_version`. LaraKube Cloud
   orders a release that names `app_version` above any that doesn't, so installed apps are offered the new
   releases as updates, and old releases stay as history.
3. **`--path` goes only on a local cluster.** Both commands refuse it when the named context isn't local
   (`Kubectl::isLocalContextName()`), or when no context is named and the environment isn't `local`.
   `local --context=<a production cluster>` is refused too. Team releases arrive as `--release-file`
   (ADR 0059) and aren't affected.
4. **One exception: an install handed to its own CI.** `app:takeover` marks the install `deploys_from: ci` in
   its own spec ConfigMap (`AppSpecStore::DEPLOYS_FROM`), which its deploy-only credential can read, and
   `app:update --path` then accepts that install. The install lifecycle carries the mark forward on every
   update. `app:handback` clears it.
5. **LaraKube Cloud's tests fail on drift.** A catalog package that differs from the published release with the
   same `version` fails Cloud's suite, naming the app and asking for a new `version`.

## Consequences

- A packaging fix ships the same day: bump `version`, publish, and installs are offered the update.
- Older LaraKube CLIs ignore `app_version` and show the package version (`v1.0.0`) until upgraded; installs
  still work.
- Testing an unreleased package means a local cluster (`kiri`, or the `local` environment).
- Desktop always reads the catalog from LaraKube Cloud, so it holds no copy that could drift.
