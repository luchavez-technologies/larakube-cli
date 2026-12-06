# Voice + video calls for Matrix (Cinny) — MatrixRTC on LiveKit

**Status:** ✅ DONE — header said "proposed — not started". Shipped 2026-08-07. Verified 2026-08-08: `meet-livekit` and `meet-lk-jwt` Running on `larakube-159.89.205.239` behind `meet.luchtech.dev`, `meet-keys` registry holds the `chat` consumer (roomPrefix `matrix-`), and a two-party call held a single 332s RTC session. See `cli/plans/completed/matrix-voice-video-calling.md`.

## Goal

Client-facing voice and video inside the existing Cinny + Synapse install, so an
external client can be invited into a room and call from a browser. Client-facing is
the operative word: this is the first tool where *call quality in front of someone
else's network* is the acceptance criterion, not just "the pod is Running".

## Licensing — all clear, verified against current sources

This is the first tool in the suite where nothing is paywalled. Verified, because
four assumptions turned out wrong elsewhere today:

| component | licence | gating |
|---|---|---|
| **LiveKit server** (SFU) | Apache-2.0 | none — self-host has no licence fee, no per-minute charge, **no participant limits**; media server, Egress, Ingress and SDKs are all Apache-2.0 |
| **Element Call** | AGPL-3.0 | none; self-hosting documented upstream |
| **lk-jwt-service** | Apache-2.0 (`element-hq/lk-jwt-service`) | none |
| **Coturn** | BSD | none |
| **Synapse** | AGPL-3.0 | already running |

LiveKit Cloud is built on the same SFU with the same APIs, so there is no
cloud-only feature to walk into later. **Re-check `element-call` and `lk-jwt-service`
before building** — both are Element-owned, and Element has moved licences before
(Synapse itself went Apache → AGPL in 2023).

## Architecture

Five moving parts; only two are new workloads of any size.

```
Cinny ──embeds──▶ Element Call widget ──▶ lk-jwt-service ──auth──▶ Synapse (openid)
                            │                    │
                            └────── LiveKit SFU ◀┘        Coturn (TURN/STUN)
```

- **LiveKit SFU** — relays media. The only component whose cost scales with usage.
- **lk-jwt-service** — the MatrixRTC Authorization Service (MSC4195). Mints LiveKit
  JWTs from a Matrix identity + room. Requires Synapse to expose a **federation or
  openid listener** — check ours before anything else.
- **Element Call widget** — a static SPA; Cinny embeds it.
- **Coturn** — TURN/STUN. Not optional for a client-facing install (see below).
- **Synapse** — advertises the SFU via `.well-known` / the MSC4143
  `rtc/transports` endpoint.

## Fit within the measured constraints

Node today: **7.75 GiB allocatable, 5560Mi used (70%), ~2.2 GiB free; 4 vCPU at 16%.**

| component | idle RAM | scales with |
|---|---|---|
| LiveKit SFU | ~150Mi | **CPU + bandwidth**, +~50–100Mi per active room |
| Coturn | ~30–80Mi | bandwidth only |
| lk-jwt-service | ~20–40Mi | nothing |
| Element Call widget | ~20–40Mi | nothing |
| **idle total** | **~250–350Mi** | |

**RAM is not the binding constraint.** An SFU relays every participant's stream to
every other participant — N in, N×(N−1) out — so CPU and bandwidth scale
quadratically with room size while memory barely moves. A 4-person client call is
comfortable on 4 vCPU; a 10-person all-hands on this box is not, and it would
contend with Postgres, which everything else depends on.

Sequence against the other two plans competing for the same headroom:

1. `infisical-to-openbao.md` — frees ~700Mi
2. `commons-connection-pooling.md` — costs ~30Mi, removes the 72/100 connection cliff
3. this — costs ~300Mi

In that order everything fits with room to spare. In any other order it is tight.

## The hard part: UDP, not Kubernetes

Everything in `larakube-shared` today is HTTP behind Traefik. This is not.

- **LiveKit** wants a wide UDP range (typically 50000–60000) plus TCP fallback 7881.
- **Coturn** needs 3478 UDP/TCP and **5349 (TURN over TLS)** — the last one matters
  specifically because a client on a locked-down corporate network will have UDP
  blocked, and `turns:5349` is what saves the call.

This is the same shape as Stalwart's mail ports, and the same machinery applies:
`hostPort` on single-node k3s plus `openToolPorts()` / `ManagesCloudFirewall` to
punch **both** the DigitalOcean cloud firewall and the host UFW. Reuse it — do not
invent a second mechanism.

⚠️ A wide `hostPort` range is a meaningful attack-surface change on a box that also
hosts mail, SSO and every Commons credential. Decide the range deliberately and
narrow it (LiveKit can be told to use a few hundred ports, not ten thousand).

## Verification gates — do these BEFORE writing manifests

Today's lesson is that the expensive failures are all assumptions that were never
checked. Three here:

1. **Cinny's call support is the whole premise.** Cinny added voice/video rooms built
   on the open-sourced Element Call library and has voice calls upstreamed, but
   confirm against **our pinned Cinny image** that the call UI is present and can
   join a MatrixRTC room. If it isn't in our tag, this plan stops until it is —
   everything else is useless without a client that can dial.
2. **Synapse must expose an openid or federation listener**, and the MSC4143
   `rtc/transports` endpoint must actually be served. There is a known upstream case
   of Synapse 1.150.0 *not* exposing it despite `msc4143_enabled=true`, which
   presents to clients as `MISSING_MATRIX_RTC_TRANSPORT`. Check the endpoint responds
   before blaming LiveKit.
3. **Federation posture.** MatrixRTC distinguishes *full-access* users (same or
   related deployment — can auto-create LiveKit rooms) from *restricted* users (can
   join existing rooms only). If the client gets an account on our homeserver they
   are full-access; if they join from their own homeserver they are restricted and
   **cannot start a call**. That decision changes the invite flow, so make it now.

## Phases

1. **Gates above.** Cinny image, Synapse listener, `rtc/transports` responding.
2. **Enum + spec.** `ClusterTool::CHAT` grows a calls axis (`chat:init --with-calls`
   or a `calls` sub-key on the matrix engine, mirroring the pooler's sub-key shape).
   Pin all four images; `check-images.php` covers them automatically.
3. **Coturn first, alone.** It is independently testable with a TURN test client and
   is the piece most likely to be wrong (firewall, TLS cert, realm).
4. **LiveKit + lk-jwt-service**, wired to Synapse's openid listener.
5. **Element Call widget + `.well-known`**, then a 1:1 call between two accounts on
   our homeserver.
6. **Client rehearsal** — a real external participant on a network we do not control,
   before the client ever sees it. Test with UDP deliberately blocked to prove the
   `turns:5349` path.

## Open questions

- Does our pinned Cinny tag have the call UI? Gates everything.
- Client on our homeserver (full-access) or federated (restricted, cannot initiate)?
- How narrow can the LiveKit UDP range be before quality suffers?
- Is a shared box acceptable for client-facing calls, or does the SFU want its own
  node? A busy call degrading Postgres would take the whole suite down — that risk is
  the strongest argument for separating it.
- Recording/Egress is Apache-2.0 too, but it is CPU-heavy and writes large files.
  Out of scope here; note it as a future S3-backed feature.
