# Matrix (Synapse) ConfigMap wiring for `mail:wire` and `sso:wire`

**Status:** ✅ DONE / SUPERSEDED — header said "planned, not started" and "Blocks: SSO and outbound email". Neither is true. Verified 2026-08-08: `chat-smtp` and `chat-oidc` Secrets both exist on `larakube-159.89.205.239`, so `mail:wire` and `sso:wire` reach Synapse today. The plan's ConfigMap approach was also superseded — `chat:init` now deletes the ConfigMap and keeps `homeserver.yaml` in a Secret.

## Problem

`mail:wire chat` and `sso:wire chat` are non-functional on the Matrix engine, and
fail in the worst possible way: they report success.

Both commands apply configuration with `kubectl set env deployment/<name>`, driven
by the schemas in `ClusterTool::smtpEnv()` / `oidcEnv()`. For the Synapse branch
those schemas name variables that do not exist:

```php
'static' => ['SYNAPSE_OIDC_ENABLED' => 'true'],
'vars'   => ['client_id' => 'SYNAPSE_OIDC_CLIENT_ID', …]
```

Synapse is configured **only** through `homeserver.yaml`. OIDC lives under
`oidc_providers`, mail under `email:`. The Docker image's `SYNAPSE_*` variables
apply solely to the first-run `generate` entrypoint, which LaraKube CLI bypasses by
mounting a pre-rendered config.

Three independent confirmations, not just the upstream docs:

1. The `chat-synapse` container in `k8s/chat/matrix.blade.php` declares **no `env:`
   block at all**.
2. The mounted `chat-synapse-config` ConfigMap is fully literal — no `${VAR}`
   substitution anywhere.
3. Synapse's documented config surface for both features is YAML-only.

So `set env` adds variables nothing reads, triggers a rollout, and exits 0.

### Current mitigation (shipped)

- `ClusterTool::configuresViaConfigFile(?string $engine)` returns true for
  CHAT+matrix.
- Both wire commands refuse with an explanation instead of no-op'ing.
- `chat:init` prints a caveat for the matrix engine rather than suggesting two
  commands that do not work.

This stops the false success. It does not deliver the feature.

## Why this is not a rename

Every other tool in the wire suite is env-configurable, so the fix for a broken
wiring has always been "correct the variable names" (SendRec, Forgejo, RECORD).
Here there are no correct names. The values must reach a **file**, which means a
second application mechanism alongside `set env`.

That mechanism is worth building properly: Synapse is unlikely to be the last
config-file-driven tool (Matrix Authentication Service, Coturn, Prometheus rules
and Loki all have the same shape).

## Design

### 1. Templating

Extend `k8s/chat/matrix.blade.php` to render optional blocks from optional vars,
so an unwired install renders exactly what it renders today:

```blade
@if($oidc ?? null)
    oidc_providers:
      - idp_id: zitadel
        idp_name: "{{ $oidc['name'] ?? 'SSO' }}"
        issuer: "{{ $oidc['issuer'] }}"
        client_id: "{{ $oidc['client_id'] }}"
        client_secret: "{{ $oidc['client_secret'] }}"
        scopes: [openid, profile, email]
        allow_existing_users: true
        user_mapping_provider:
          config:
            localpart_template: "{{ '{{ user.preferred_username }}' }}"
            display_name_template: "{{ '{{ user.name }}' }}"
            email_template: "{{ '{{ user.email }}' }}"
@endif
```

Two things to get right here:

- **Blade vs Jinja collision.** Synapse's `user_mapping_provider` templates use
  `{{ }}`, the same delimiters as Blade. They must be escaped (`@{{ … }}` or a
  wrapped literal) or Blade will eat them. This is the single most likely thing to
  silently produce a broken config.
- `email:` keys — **verified against the running v1.120.0**, not documentation, by
  grepping `synapse/config/emailconfig.py` inside the pod:

  ```
  enable_notifs, notif_from, smtp_host, smtp_port, smtp_user, smtp_pass
  ```

  Those six are the complete set needed. No others.

### 2. `homeserver.yaml` must become a Secret — RESOLVED

Both questions answered by grepping the running v1.120.0 pod, not the docs:

| Key | File indirection available? |
|---|---|
| `client_secret` | **yes** — `client_secret_path` exists in `config/oidc.py` |
| `smtp_pass` | **no** — `config/emailconfig.py` has no `_path` key at all |

So the SMTP password *must* be inline in `homeserver.yaml`. A per-secret file mount
cannot cover both, which settles the question: **render `homeserver.yaml` into a
Secret rather than a ConfigMap.**

That is the right move regardless of this feature, because the current ConfigMap is
already leaking. Read live from the cluster:

```
14: database:
19:     password: "…"                       ← Commons chat_matrix password
26: registration_shared_secret: "…"
```

Both plaintext in `chat-synapse-config`, readable by anyone who can `get configmap`
in `larakube-shared` without any access to Secrets. The shared secret is not merely
a credential — it authorises account creation on the homeserver, bypassing the
`enable_registration: false` that is set two lines above it.

**This is a pre-existing exposure, independent of SSO/mail wiring, and is the
strongest argument for doing the Secret migration first as its own change.**

Once `homeserver.yaml` lives in a Secret, `client_secret_path` is no longer needed —
inline is fine for both. Keep it simple and render both inline.

### 3. Application mechanism

Add a config-file applier next to the existing env applier. Sketch:

```php
// InteractsWithConfigFileTools (new trait)
applyConfigFilePatch(string $kubectl, ClusterTool $tool, array $values): bool
```

It should:

1. Read the current values back (see §4).
2. Re-render the tool's manifest with the merged values.
3. Apply, then `rollout restart` — a ConfigMap change does **not** restart a pod
   on its own, the same trap already handled for Forgejo with a checksum
   annotation. Add `larakube.io/config-checksum` to the pod template.

`sso:wire` and `mail:wire` branch on `configuresViaConfigFile()` and call this
instead of `set env`. The Zitadel-side application registration is unchanged —
only the tool-side application differs, exactly as `usesCliOidc()` already does
for Forgejo.

### 4. Read-back, or wiring will destroy itself

This is the hazard that has bitten repeatedly in this codebase (Forgejo's registry
token, the split `.env`, `runnerSecret => 'pending'`).

`chat:init` re-renders `chat-synapse-config` from scratch. Once SSO is wired, a
plain `chat:init` re-run **erases the `oidc_providers` block**, silently logging
everyone out of SSO.

So:

- Store the wired values in the `chat-oidc` / `chat-smtp` Secrets (source of truth).
- `chat:init` reads those Secrets and re-renders the blocks if present — same
  read-or-generate discipline now used for every Forgejo credential.
- Add a test asserting a re-render with the Secrets present keeps both blocks.

### 5. Unwire

`sso:unwire` / `mail:unwire` must drop the block and the Secret, then restart.
Removing the Secret alone leaves a `homeserver.yaml` pointing at missing files,
which makes Synapse fail to boot — worse than leaving it wired. Order matters:
re-render without the block first, apply, then delete the Secret.

## Verification

Nothing here is provable by unit tests alone; the failure mode is precisely
"config looks applied but isn't". Required checks:

1. **Rendered YAML parses** and contains the blocks — extend
   `tests/Unit/` with a render + `Yaml::parse` assertion, as
   `ForgejoSecretPersistenceTest` does.
2. **Blade did not eat the Jinja templates** — assert the rendered output still
   contains `{{ user.preferred_username }}` literally.
3. **No secret material in the ConfigMap** — assert the rendered ConfigMap
   contains neither the client secret nor the SMTP password.
4. **Re-render idempotency** — render twice with Secrets present, assert both
   blocks survive.
5. **Live**: sign in through Zitadel end to end, and send a real invite email.
   Synapse logs the OIDC handshake; `mail:queue` on the Stalwart side confirms
   delivery.

## Scope boundary

Mattermost has been removed from the codebase. The `configuresViaConfigFile()` guard
is now the only path for the chat tool — env-var wiring is gone.

## Suggested order

1. **Migrate `homeserver.yaml` to a Secret** — standalone, no new features, fixes a
   live plaintext exposure of the Commons DB password and the account-creation
   shared secret. Ship this first.
2. Read-back plumbing (§4), so nothing built afterwards can be erased by a re-run.
3. `email:` block + `mail:wire` support — smaller, six known keys, easy to verify
   end to end by sending a real message.
4. `oidc_providers` block + `sso:wire` support — larger, and the Blade/Jinja
   delimiter collision lives here.
5. Unwire for both (§5).

## Open questions

- Cinny needs no changes for SSO (it delegates to the homeserver), but confirm
  against the pinned `v4.12.3` before closing the work out.
- Does `sso:unwire` need to revoke the Zitadel-side application too, or only drop
  the Synapse block? Check what the existing tools do so Matrix matches.

## Resolved

- `client_secret_path` **exists** in v1.120.0 (`synapse/config/oidc.py`).
- `smtp_pass` has **no** file indirection (`synapse/config/emailconfig.py`).
- Email keys are exactly: `enable_notifs`, `notif_from`, `smtp_host`, `smtp_port`,
  `smtp_user`, `smtp_pass`.
- The Commons DB wiring in `matrix.blade.php` is correct — verified live, Synapse
  connects to `postgres.larakube-plex.svc.cluster.local` and the bundled
  `chat-synapse-db` is properly fenced behind `@if($noPlex)`.
