# Migrate the secrets backend: Infisical → OpenBao

**Status:** ✅ DONE — header said "in progress". Verified 2026-08-08: `SecretsBackend` has exactly one case (`OPENBAO`) — Infisical is fully gone from the enum — and `larakube-secrets/openbao-backend` + `external-secrets` have been Running on `larakube-159.89.205.239` for 8d.

---

## Executive Progress Summary

All technical implementation phases (Phases 0 through 5) plus ESO integration and backup/restore safety tooling have been built into the CLI codebase:

1. **Phase 0 (Abstraction Seam)**: Vendor-neutral trait `SyncsClusterSecrets.php`, `SecretsBackend.php` Enum (`INFISICAL`, `OPENBAO`), and updated CLI Command classes.
2. **Phase 1 (External Secrets Operator - ESO)**: 
   - Created `resources/views/k8s/secrets/eso.blade.php` deploying ESO controller (`ghcr.io/external-secrets/external-secrets:v0.9.18`) inside `larakube-secrets` namespace.
   - Created `resources/views/k8s/secrets/eso-sync.blade.php` rendering OpenBao token-authenticated `SecretStore` and KV v2 `ExternalSecret` (`refreshInterval: 1m`, extracting environment key `production`).
3. **Phase 2 (OpenBao Provisioning)**: Created `resources/views/k8s/secrets/openbao.blade.php` (ConfigMap `bao.hcl`, Deployment with official image `openbao/openbao:2.6.1`, Service on port `8200`). Updated `SecretsInitCommand.php` to deploy OpenBao + ESO together in `larakube-secrets`.
4. **Phase 3 (Data Migration & Backup CLI)**:
   - `secrets:export`: Exports secrets from Infisical API to a local JSON file.
   - `secrets:import`: Imports secrets from JSON into OpenBao (handles automatic init, unsealing, KV v2 engine mounting, and credential storage in `openbao-bootstrap` secret).
   - `secrets:migrate`: Orchestrates `export -> diff table -> import -> ESO/Secret sync` with `--dry-run` support.
5. **Phase 4 & 5 (Engine-Aware Teardown & Ingress Cutover)**:
   - `secrets:remove`: Safely removes target engine (`infisical` or `openbao`). Removing Infisical drops Plex database and releases ingress `secrets.luchtech.dev` for OpenBao.

---

## File Modifications & Architecture Map

| File Path | Description / Changes Made |
|---|---|
| `app/Enums/SecretsBackend.php` | Vendor-agnostic enum for `INFISICAL` and `OPENBAO` (`openbao/openbao:2.6.1` official Docker Hub image). |
| `app/Traits/SyncsClusterSecrets.php` | Trait with `secretsBackendAvailable()`, `pushClusterSecret()`, `syncClusterSecretToNamespace()`, and ESO CRD sync. |
| `app/Traits/InteractsWithSecrets.php` | Secret backend readiness check, `secretsBackendReady()`, `openBaoApi()` HTTP client, `isSecretsInstalled()`. |
| `app/Commands/Secrets/SecretsInitCommand.php` | Deploys OpenBao + ESO in `larakube-secrets`. |
| `app/Commands/Secrets/SecretsExportCommand.php` | Reads all environments and raw secrets from Infisical API `/api/v2/workspace/{projectSlug}`. |
| `app/Commands/Secrets/SecretsImportCommand.php` | Imports JSON backup to OpenBao KV v2, automatically initializing and unsealing OpenBao on first run. |
| `app/Commands/Secrets/SecretsMigrateCommand.php` | CLI command orchestrating export -> diff -> import with `--dry-run` and `--force` flags. |
| `app/Commands/Secrets/SecretsRemoveCommand.php` | Engine-aware teardown command; prompts user or checks `--engine=` flag to prevent wiping active Infisical. |
| `resources/views/k8s/secrets/openbao.blade.php` | Blade manifest emitting OpenBao ConfigMap (`bao.hcl`), Deployment (`2.6.1`), and Service. |
| `resources/views/k8s/secrets/eso.blade.php` | Blade manifest deploying External Secrets Operator inside `larakube-secrets`. |
| `resources/views/k8s/secrets/eso-sync.blade.php` | Blade manifest for ESO `SecretStore` (token authentication to OpenBao) and `ExternalSecret` (KV v2 extraction). |

---

## Live Cluster Execution Steps

```bash
# 1. Rebuild Binary:
cd cli && ./build

# 2. Deploy OpenBao & External Secrets Operator into larakube-secrets:
larakube secrets:init production --engine=openbao --context=larakube-159.89.205.239

# 3. Migrate Secrets from Infisical to OpenBao & Wire ESO:
larakube secrets:migrate production --from=infisical --to=openbao --context=larakube-159.89.205.239

# 4. Remove Infisical (Drops Infisical DB from Plex, releases ingress secrets.luchtech.dev):
larakube secrets:remove production --engine=infisical --context=larakube-159.89.205.239
```

### Post-Migration Ingress & Web UI Access:
Once Infisical is removed in Step 4, `secrets.luchtech.dev` routes to OpenBao (`openbao-backend.larakube-secrets.svc.cluster.local:8200`). You can log into OpenBao's Web UI via Zitadel OIDC SSO, and ESO will continuously sync any manual secret changes to Kubernetes in real-time.
