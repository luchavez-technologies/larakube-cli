# larakube-backup-tools

`ghcr.io/luchavez-technologies/larakube-backup-tools:<version>`

The one image every LaraKube backup step runs inside the cluster. It is built
from Alpine Linux with Alpine's own packages, for `linux/amd64` and
`linux/arm64`, and published by `.github/workflows/backup-tools.yml`.

## What's in it, and why

| Tool | Version | Why the backup needs it |
| --- | --- | --- |
| `kubectl` | 1.37 | Streams each database dump and volume archive out of the pod that owns it (`kubectl exec`), so the backup never has to mount the apps' volumes itself. kubectl supports servers one minor version either side, so 1.37 covers clusters on Kubernetes 1.36 to 1.38. |
| `openssl` | 3.5 | Encrypts every item (AES-256, key from the passphrase) before anything leaves the cluster. Nothing is uploaded unencrypted. |
| `aws` (AWS CLI v2) | 2 | Uploads to any S3-compatible storage (Cloudflare R2, Backblaze B2, DigitalOcean Spaces, AWS S3), writes the manifest and prunes old backups. |
| `sqlite3` | 3.54 | Takes SQLite's online backup: a consistent copy of a live database while the app keeps writing. Copying the files with `tar` can catch the database and its write-ahead log out of step. App images don't ship `sqlite3`. |
| GNU `tar` | 1.35 | Its `--transform` puts those SQLite copies back under their original names in the volume archive, so a restore works the same as for any volume. Alpine's built-in BusyBox `tar` doesn't have it. |
| `bash`, `gzip` | | The dump step's script runs in bash; dumps and archives are gzipped. |

## Where it runs

- **The nightly backup CronJob** (`backup:schedule`), in all three of its steps. They stay separate containers so each holds only its own secret:
  - `dump` has cluster access (kubectl) and collects the dumps and archives;
  - `encrypt` has the passphrase (openssl);
  - `upload` has the storage keys (aws).
- **The SQLite helper pod**, for any app whose package lists SQLite files under `backup.volumes[].sqlite` (n8n, Grafana, Metabase, NetBird, PocketBase, Vaultwarden and WordPress when they run on SQLite). It runs on the app's node, mounts the same volume, takes the online backup and streams the archive. Both `backup:run` and the CronJob use it.
- **Paused apps:** the same helper pod archives the volume of an app scaled to zero, which has no running pod to `exec` into.

`backup:run` and `backup:restore` themselves run on the operator's machine and use its own tools. Only the steps that must run inside the cluster use this image.

## Why one image of our own

Before this image, the CronJob pulled three outside images (`alpine/k8s`, `alpine/openssl` and `amazon/aws-cli`), each pinned separately and none with `sqlite3`. One image means one version to check, one place to bump kubectl when clusters move on, and no outside image that can disappear from a registry.

## Changing it

1. Edit the `Dockerfile`. Check the current Alpine release and its package versions first (pkgs.alpinelinux.org), and keep kubectl within one minor version of the clusters LaraKube supports.
2. Bump `VERSION`. A version already published is never rebuilt, so a change without a new version is not published.
3. Update the version the LaraKube CLI pins.
4. Push to `develop` or `main`; the workflow checks every tool runs, then builds, pushes and attests the image.
