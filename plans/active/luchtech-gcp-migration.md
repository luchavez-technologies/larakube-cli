# Move LuchTech's important apps off DigitalOcean onto a smaller GCP server

**Goal:** a new, smaller GCP server runs the apps chosen below, restored piecemeal from LaraKube backups. Everything else on `larakube-159.89.205.239` is retired with DigitalOcean. The move doubles as the first full restore drill.

## What moves, what goes (decided)
- **Moves:** Vaultwarden, Zitadel, Stalwart, Bulwark, chat (Synapse, MAS, Element web and Admin, coturn), meet (LiveKit), NetBird (keeps Element Admin VPN-only), oCIS, Outline, Forgejo (+ CI runner), Twenty (needed by Christine).
- **Comes along as base:** OpenBao, Plex Commons (Postgres, Valkey, SeaweedFS; headless Chrome off), External Secrets, Reloader, Traefik, ExternalDNS (about 750 MB).
- **Deleted:** projects astroboy, reactor, portal, doctor (luchtech-production is empty); monitoring, Headlamp, n8n, Documenso (not running) and Plex Commons' headless Chrome (nothing uses it).
- **Size (decided rule):** no bigger than DigitalOcean's 4 CPU / 8 GB, smaller where possible; the point is saving money. The moving set uses about 4.1 GB with the system, so start at **2 CPU / 8 GB**, with Forgejo's CI runner capped (e.g. 1 CPU) so a build slows down instead of starving the apps. Step up to 4 CPU / 8 GB only if builds are too slow.
- **Every moving app has a catalog package** (vaultwarden, zitadel, stalwart, bulwark, matrix, livekit, netbird, ocis, outline, forgejo, twenty, plus openbao, plex, external-dns); Phase 1's name check shows which ones drift from the live installs.

## Phase 1: make the moving apps restorable (LaraKube CLI + Cloud)
- `credentials_secret` in app-schema, used by the lifecycle and backups; OpenBao package 1.0.1 keeps `openbao-secrets-<instance>`.
- For OpenBao, Plex Commons and each moving app: render its package for the live install and compare names (the OpenBao check). Fix each drift in its package as a new release.
- Move those installs onto their packages with `app:update` (kiri first where it exists), so backups carry every app's keys.
- If chat moves: the Matrix package lacks MAS (Element X logins) and Element Admin, which the live built-in chat runs. Add both as a new Matrix release (Element Admin VPN-only, as today) before moving it.
- Refresh the nightly job (`backup:schedule`) so it uses backup-tools and the new targets.

## Phase 2: rehearse on the GCP server
- Create it (`cloud:create`), then install the cluster base, OpenBao and Plex Commons from packages.
- Restore a fresh backup in order: OpenBao (volume + unseal key), the Commons databases and buckets of the moving apps only, Zitadel, then each app (install from its package, then `backup:restore` its database, volume and keys).
- Check each app on temporary hostnames while DigitalOcean keeps serving.

## Phase 3: cut over (maintenance window)
- Pause the moving apps on DigitalOcean, take a final backup, restore it on GCP.
- Switch DNS (GCP's ExternalDNS takes the records), then check TLS, SSO login, Vaultwarden sync, mail in and out, and chat.
- Final backup of everything being deleted, kept in R2 for a set time, then stop DigitalOcean for 14 days and destroy it (`cloud:destroy`).

## Risks to plan around
- Forgejo's registry serves LaraKube Cloud's own images (staging and production pull `git.luchtech.dev/luchaveztech/larakube-cloud`): it must be up on GCP before Cloud's next deploy after cutover.
- Before backing up for the move: a Forgejo package cleanup rule (keep 10 versions, drop older than 14 days). 475 Cloud image versions made SeaweedFS 16 GB of the 17 GB nightly backup.
- Mail: Stalwart's sending IP changes, so the PTR record, SPF, DKIM records (`dns:pin`) and reputation all need handling.
- Element calls use LiveKit (meet): both move, and LiveKit's UDP ports need the GCP firewall opened too.
- Zitadel goes first: every SSO-wired app depends on it, including apps being deleted (they simply go).
- coturn needs its UDP ports opened in the GCP firewall.

## Open questions for James
- How long to keep the final backup of the deleted projects and apps?
- What GCP region, and when is a maintenance window that suits LuchTech's users?
