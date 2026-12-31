# 0073. An app can have several databases on one login

## Status

Accepted

## Context

An app got exactly one Commons database. Some apps are two programs that each need their own: Matrix keeps messages in one and its sign-in service keeps accounts in another. Putting the sign-in service in a schema of the messages database fails, because its migrations name `public` themselves.

Such an app may also have people sign in on another of its addresses than the first, while the redirect address was always built from the first.

## Decision

- `requires.database.extra` lists the names of more databases (Postgres only). Each is `<slug>_<name>_<instance>`, owned by the app's one login, and read in manifests as `${requires.database.extra.<name>}`. The saved binding holds them under `extra`.
- An update to a package that adds one creates only that database.
- To backups and moves, an extra database is `database.<name>` (ADR 0071). A restore gives it to the app's login, which does not share its name.
- Removing the app drops the extra databases first, because dropping the main one drops their owner.
- `wiring.oidc.host` names the subdomain the sign-in provider sends people back to.

## Consequences

- One password covers all of an app's databases, so rotating it is still one change.
- An install whose main database has a name LaraKube did not choose can't be given another one. Its record must name every database already.
