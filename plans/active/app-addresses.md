# More than one address for an installed app, and moving it to a new one

## What I found
- The LaraKube CLI already has both mechanisms: `tool:alias` (extra address) and `tool:rebind` (move to a new address).
- An install's parts, database and login are named after a pinned instance slug, not the live address. A move keeps all of them.
- The app engine already renders extra addresses into the router rule and certificate (`RenderContext::aliasHosts`).
- `tool:rebind` already handles packaged apps, including a renter's space. `tool:alias` refuses them ("Unknown tool").
- Neither is reachable from LaraKube Cloud: no `cloud:*` verb, no runner entry, no control.

## Step 1: LaraKube CLI
- Let `tool:alias` take a packaged app: record the address on its registry row, then re-render through `AppLifecycleManager` as rebind does.
- Add `cloud:apps:address:add` and `cloud:apps:address:remove` (`--kubeconfig --domain --address --guest --json`).
- Add `cloud:apps:move` (`--domain --to --keep-old --guest --json`). `--keep-old` turns the old address into an extra one in the same run.
- All three call the same code as `tool:alias` and `tool:rebind`; no second way.
- Check first, with a test: do `cloud:apps:update` and `cloud:apps:env:set` carry extra addresses over? If not, fix it there, or an update would drop them.
- Refuse an address another app or project already serves (the engine's existing check).
- Idempotent: adding an address twice, or moving to the current address, changes nothing.

## Step 2: runner
- Add the three verbs to `entrypoint.sh` and `scripts/smoke.sh`.

## Step 3: LaraKube Cloud
- Three operations in `OperationLauncher`, mapped to the verbs.
- Store extra addresses on the install; after a move, update the install's address everywhere Cloud keys on it (backups, team release follow, rent, activity). I will list every such place before coding.
- On a rented space, a new address goes through the same ownership check as a custom domain today (`CustomDomainVerifier`).
- App page: an "Addresses" card. Main address, extra ones, "Add an address", "Remove", "Make this the main address".
- "Make this the main address" confirms first and says: the app restarts, `APP_URL` changes, the old address keeps working unless removed.
- An install whose repo deploys itself (handed over): a move also needs the address changed in the repo. First version: refuse and say to hand it back first.
- Wording for non-developers: "address", never "alias", "host" or "ingress".

## Checks
- CLI: full suite. Local run on kiri with a packaged Laravel app in a guest space: add, remove, move with and without `--keep-old`, then update, and confirm both names still answer and the database is the same.
- Cloud: full suite on the host; browser check on cloud.test.
- Nothing is run on the rental server without you and Leo.

## Release order
- CLI to develop, release PR, stable runner built, then Cloud main (you push).
- This plan lives here; `cloud/plans/active/app-addresses.md` and `runner/plans/active/app-addresses.md` point to it.


## Decided
- Extra addresses are free, and an app can have 5 at most (`AppLifecycleManager::MAX_EXTRA_ADDRESSES`).
- An install's extra addresses are kept on its own record (`aliasHosts` in the spec ConfigMap) and mirrored to the registry row, so an update by a deploy-only credential keeps them too.
- Adding or removing an address applies the install's Ingresses only. A move applies the whole app, because what it reads about its own address changes.
- An app that ships its own Ingress can't take an extra address; the command says so.
