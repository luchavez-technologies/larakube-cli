# Plan: Self-hosted team VPN (`vpn:init`)

**Status:** ✅ BUILT — header said "proposed, not yet built". Verified 2026-08-08: `vpn:init` ships along with `vpn:grant`, `vpn:join`, `vpn:revoke`, `vpn:show`, `vpn:users`, `vpn:wire`, `vpn:unwire`.

## 1. Why NetBird, not Tailscale/Headscale/wg-easy

- **Tailscale** — best client UX, but the control plane is proprietary SaaS.
  Doesn't meet "self-hosted."
- **Headscale** — self-hosted reimplementation of Tailscale's control server,
  reuses Tailscale's polished clients, but is YAML-config-only with no admin
  dashboard, and you own patches/backups/TLS/IdP integration yourself.
- **wg-easy** — simplest raw-WireGuard-plus-web-UI option, but each teammate
  needs a manually generated config file/QR code imported per device — more
  per-person friction than the goal here, and its own docs say never expose
  its admin UI publicly.
- **NetBird** (chosen) — built to be self-hosted from day one: a single
  unified server container (management + signal + relay, since v0.65,
  Feb 2026) stands up in ~5 minutes on a 1 CPU/2GB box. Own polished clients
  (Mac/Windows/Linux/mobile): install, log in via SSO (Keycloak/Azure AD/etc.),
  connected — no config files, no QR codes. Group-based ACLs + audit trail
  built in. This is the one that actually solves "non-technical teammates need
  access too," which port-forward-gated RBAC (discussed and rejected as
  clunky for this audience) doesn't.

## 2. Architecture — cluster stack

Extends `SharedClusterService` (same shape as `GRAFANA`):

- `case VPN = 'vpn'` — template `k8s.vpn.shared`, `hostPrefix() => 'vpn'`,
  `isLocalOnly() => false` (this only matters for cloud — a local VPN makes
  no sense), `presenceProbe()` on the NetBird management `Deployment`.
- Namespace `larakube-vpn` — own namespace, same isolation reasoning as
  `password:init`/`secrets:init` (`password-secrets-managers.md` §3–4).
- **The control-plane host is deliberately public**, unlike every other
  service this conversation has discussed gating — a VPN coordination/relay
  server *has* to be internet-reachable so roaming laptops can find it. This
  isn't a contradiction; it's how Tailscale's own SaaS control plane works
  too. Real auth (SSO) is the gate here, not network placement.
- New command `App\Commands\Vpn\VpnInitCommand`, signature mirrors
  `MonitorInitCommand`: `vpn:init {environment?} {--context=} {--domain=}
  {--remove}`.

## 3. The actual payoff: a routing peer, not just device-to-device mesh

The point of self-hosting this isn't "teammates can reach each other's
laptops" — it's **teammates reaching cluster-internal services without a
public Ingress for those services at all.** NetBird supports advertising a
subnet route from a peer. Plan:

1. `vpn:init` also deploys a small NetBird **client** pod inside the cluster
   (a routing peer, not the server), configured to advertise the cluster's
   internal Service CIDR (or specific namespaces) as a route.
2. Any teammate who's joined the mesh (installed the client, logged in via
   SSO — no cluster credentials, no kubeconfig, no `kubectl` involved) can
   then reach `grafana.larakube-shared.svc.cluster.local` or similar directly,
   the same way they'd reach a normal LAN service.
3. No port-forward, no `kubectl` access needed at all — this is what
   directly answers "how easy is this for a teammate with no code/cluster
   access": install an app, log in, done.

## 4. What this unlocks for other `:init` dashboards

Once the routing peer exists, other shared-cluster UIs can **drop their
public Ingress entirely**, shrinking attack surface to zero for those
services instead of relying on IP-allowlisting a public endpoint:

- **Grafana** (`monitor:init`) — candidate to go VPN-only.
- **GlitchTip** (`errors:init`) — candidate to go VPN-only.
- **SeaweedFS admin UI** (the discussion that started this whole thread,
  `oss-tools-licensing-audit.md` §"Can we have SeaweedFS UI on production
  setups") — candidate to go VPN-only instead of the public-ingress-plus-
  password approach previously discussed, or layer both as defense-in-depth.
- **Deliberate exception: Vaultwarden (`password:init`) and NetBird's own
  admin dashboard stay on a normal public Ingress with their own auth.**
  Gating either behind the VPN creates a chicken-and-egg lockout — a
  teammate needs *some* reachable system to get their VPN invite/credentials
  from before they can join the mesh.

## 5. Open questions

- How do other `:init` commands opt into "VPN-route-only" vs. "keep a public
  Ingress"? A `--private` flag on `monitor:init`/`errors:init`, or a generic
  follow-up command that flips an existing install from public to
  VPN-only? Not decided.
- Does NetBird's group/ACL model map onto LaraKube's existing scoped-RBAC
  teammate tiers (view/edit/admin, `rbac-teammate-access.md`), or stay a
  separate concept with its own group management? Two different systems
  answering "who can reach what" is worth reconciling, not shipping in
  parallel unexamined.
- Split-tunnel (only advertise the cluster's internal routes) vs. full-tunnel
  (route all internet traffic through the VPN) — recommend **split-tunnel**:
  keeps scope to "reach internal dashboards," avoids taking on general
  internet-egress liability/performance concerns that come with being a full
  VPN provider for a team's whole traffic.
- Backup/HA story for the management server's state store (SQLite by default;
  Postgres for HA) — not designed yet.

## 6. Licensing

NetBird: client code BSD-3-Clause; the server components you'd actually
self-host — management, signal, relay — are **AGPL-3.0**. Same
unmodified-deployment-is-fine rule as the rest of `oss-tools-licensing-audit.md`
(Vaultwarden/Grafana/Loki/MinIO/Garage): deploy the stock server images,
don't fork them, and no disclosure obligation triggers.

## Related

- `plans/active/oss-tools-licensing-audit.md` — where the SeaweedFS-admin-UI
  question that led here originated.
- `plans/active/password-secrets-managers.md`, `plans/active/errors-init.md`
  — sibling `SharedClusterService`-pattern commands from the same roadmap.
- `rbac-teammate-access.md` (memory) — the existing scoped-RBAC system this
  plan's open question #2 needs to reconcile with.
