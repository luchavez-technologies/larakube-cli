# 0072. An app moves between servers without a backup in between

## Status

Accepted

## Context

An owner with two servers wants an installed app, with its data, on the other one. `backup:run` followed by `backup:restore-app` can do it, but only when both servers have a backup destination, a recovery key is at hand, and a full backup of the old server has been taken for the sake of one app. LaraKube Cloud needs one button that asks for none of that.

## Decision

`app:transfer` reads one app's items off the old server into a private working folder and fills the install on the new server from that folder. It is the collecting half of `backup:run` (`CollectsBackupItems`) and the filling half of `backup:restore` (`restoreSecret`, `restoreDatabase`, `restoreVolume`), with no upload, download or encryption between them. Items are matched by what each is to the app (ADR 0071), never by name.

- The app must already be installed at the same address on the new server. The move fills it, it does not create it.
- Nothing changes on either server until every item has been read and every item has a place.
- The old copy is paused before the new one is filled, then its Ingresses for the address are removed (kept first in a ConfigMap beside it) so its server stops claiming the DNS record. The old copy and its data are never deleted.
- Running it again is safe: a paused old copy is started to be read, the new copy is overwritten again, and an address already released stays released.
- Each stage prints a `::step <key>` line (`checking`, `copying`, `pausing`, `filling`, `address`). The runner passes these to LaraKube Cloud, signing them itself: the LaraKube CLI never holds the callback token.
- LaraKube Cloud calls it through `cloud:apps:transfer`, with a short-lived kubeconfig for each server. The source kubeconfig's entries are renamed so the two cannot hide each other when merged.

## Consequences

- No backup destination is needed on either server, and nothing leaves the job that runs the move.
- The data passes through the machine or job running the command, so an app is limited by that working space. The app is measured first (databases as they are on the server, disks and buckets), and one that would leave less than 1 GB free is refused before anything is read or paused. A bucket over 5 GB is refused too. A Postgres dump is loaded while it is unpacked, so it never takes its unpacked size.
- What was written to the old copy between its read and its pause is not carried. The window is the length of the copy.
- A move does not replace backups: the old copy is the only fallback, and only until its owner removes it.
