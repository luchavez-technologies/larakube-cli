# 0071: A Backup Says Which App Owns Each Item

**Status:** Accepted

## Context

A backup's manifest listed its items by kind and name only: a database, a volume, a bucket, an app's keys. Restoring put each one back under the same name, so a backup could only repair the install it was taken from. It could not fill a fresh install of the same app, on the same server or another one, because a new install has other names (its database, its claims and its keys Secret are named after the install).

Moving an app between servers needs exactly that: install the app at the destination, then fill it from the backup.

Two ways to match old items to a new install were weighed:

- **Rewrite names by pattern** (swap the old install's name for the new one inside each item's name). It needs no change to backups, but names are not built the same way for every kind, and a wrong guess restores one app's data into another.
- **Record, at backup time, which app each item belongs to and what it is to that app.** The backup already works from each installed app's bindings and its package's `backup:` list, so the owner is known when the item is saved.

## Decision

Each manifest item of an installed app carries three more fields:

- `app`: the app's slug.
- `instance`: the install it was taken from.
- `role`: what the item is to the app, in the app's own terms. A database or bucket takes the key of the binding it came from (a bucket adds its position, `storage#0`); a volume takes its claim key from the package; the keys Secret is `keys`; a connection Secret takes the token it is named with (`oidc`, `smtp`, `custom`).

An app's connections are saved with it: its sign-on and email settings, when its package can be connected to them, and the settings its owner added. They are Secrets written by `sso:wire`, `mail:wire` and the app's settings, outside the app's data, so a backup without them brings an app back with its data and none of its connections. Unlike the keys Secret they are optional: an app that was never connected has none, and that is not a failed backup.

The server-wide backup (`backup:run` and the scheduled job) and a renter's backup job all write them, from one place (`backupItemOwners()`). Items that belong to no installed app (the Commons object store, built-in tools) stay as they were.

`backup:restore-app --app= --from= --into=` restores one app's items into an install of that app, matching on kind and role. The app must already be installed: the command fills it and never creates it. If any item of the app has no place in the target install, nothing is restored. A backup taken before this record existed is refused with a request to take a new one.

LaraKube Cloud reaches it through the existing backups suite (`cloud:suite:run backups --action=restore-app`), so the runner needs no new verb.

## Consequences

- The manifest stays version 1: the fields are additions, and every reader that ignores them works as before.
- Names never have to be guessed. A package that renames a binding or a claim between versions breaks the match, which is reported instead of restored wrongly; the fix is to install the version the backup was taken from.
- Keys are restored before data, since data written with the old keys can't be read with the ones a new install generates. The app has to be restarted afterwards, as after any restore.
- A connection points at another app (the sign-on provider, the mail server). Restoring it keeps the app connected only while that other app still answers at the same address.
- The settings an owner added that are not hidden are kept in a ConfigMap, which a backup does not hold. Only the hidden ones travel.
- A renter's space has the same name on every server, so the backups a renter took on one server are found at the same place in their own storage from another.
