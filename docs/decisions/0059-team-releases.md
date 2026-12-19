# 0059. Team releases: signed for one team, never served for download

- **Status:** Accepted
- **Deciders:** James Carlo Luchavez

## Context

LaraKube Cloud lets a team turn its own repo into an app and install it on its servers. Every push to the
publishing branch builds a version. Staff can't review each push, and the repo can be private, so these
versions can't be store releases: a store release is reviewed, signed with the store key, and served to
anyone by Cloud's release API.

## Decision

A **team release** is a version of a team's own app that only that team may install.

1. LaraKube Cloud signs it with a **team-release key**, a key separate from the store keys. The LaraKube CLI
   keeps the two lists apart (`templates.team_keys` and `TrustedKeys::teamKeys()` beside
   `templates.trusted_keys` and `TrustedKeys::all()`). A team key never verifies a store release, and a store
   key never verifies a team release. Staging keys and the source-checkout dev key follow the same channel
   rules as the store's (`TrustedKeys`, ADR 0048).
2. The signed manifest names the team (`team`). A store release names none.
3. Cloud never serves a team release from its public release API. It hands the signed release to the runner
   Job as a file: `cloud:apps:install <slug> --release-file=… --team=<team>`.
4. The LaraKube CLI installs a team release only when a team key verifies it and the team it names is the
   `--team` given. It refuses a release that names a team when it comes from the store download path.
5. `templates:keys` lists team keys too, so the runner image's `app.larakube.cli.trusted-keys` label tells
   Cloud whether that runner can install a release signed with a given team key.

Team releases still pass the same package validation as store releases (images pinned by digest, the
community manifest rules). On a shared server they install inside the team's guest namespace and limits
(ADR 0047). Cloud labels them "Not reviewed by LaraKube".

## Consequences

- A new team-release key reaches a runner only in a LaraKube CLI release that lists it, like a new store key.
- Releasing a version to the store stays a separate step: staff review it and the store key signs it.
- The runner trusts Cloud for which team is installing, as it trusts Cloud for everything else in the Job.
  The signed team binding stops one team's release from being installed for another by a mistake in Cloud.
