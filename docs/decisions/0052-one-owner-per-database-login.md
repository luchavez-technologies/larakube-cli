# 0052: Every database login has one owner, and one service manages it

**Status:** Accepted

## Context

A database login's password lives in the database, in OpenBao when it is installed, in the app's Kubernetes Secret, and often in `.env`. About 30 commands each repeated the steps that keep these in line: the `*:init` commands, the `plex:*` commands, and `secrets:wire`/`secrets:rotate`. A step that failed partway left the copies disagreeing. The copies then fell back to a locally generated password and reported success, and nothing ever logged in to check. This caused repeated outages (Zitadel, Forgejo, Vaultwarden, Chat, Stalwart, and projects joined to Plex Commons).

## Decision

1. **One owner per login.** OpenBao owns it when OpenBao is installed. A Kubernetes Secret next to the database owns it when OpenBao is not. Only the owner sets the password; the CLI never runs `ALTER ROLE ... PASSWORD` for an OpenBao-owned login, it asks OpenBao to rotate.
2. **The owner is recorded, never inferred.** A `larakube-database-logins` ConfigMap next to the database records each login's engine, role, owner and delivery targets. A failed API call never changes the owner.
3. **No silent fallback.** If the owner cannot be reached (OpenBao sealed or unreachable, sync not set up), the command stops, names the failed step and the command that fixes it.
4. **Passwords are delivered only through Kubernetes Secrets,** never written to `.env`.
5. **A real login ends every change.** A one-shot pod in the app's namespace loads the delivered Secret and connects. Only a successful login counts as done.
6. **One service.** `App\Services\Databases\DatabaseLogins` (`ensure`, `check`, `rotate`) is the only code that creates, rotates or delivers a database login. It is idempotent, so running any caller again repairs a half-finished state. `larakube up` calls it for a project's logins before waiting for the app.
7. **Rotation.** Scheduled rotation runs only on non-local clusters. Local clusters rotate on demand only, through the same code. Production moves to alternating logins (two roles per app, rotate the one not in use) before rotation becomes frequent.

## Consequences

- The per-command copies, `resolveManagedDbPassword()` and the `.env` password fallback are removed as callers move onto the service.
- A cluster without OpenBao has working, checked logins and on-demand rotation; installing OpenBao later hands logins over through `secrets:wire`.
- Commands can now fail where they used to "succeed" with a broken login. That is intended.
- Plan: `plans/active/one-database-login-service.md`.
