# 0076: A Project's Files Can Live in a Bucket Outside Its Server

**Status:** Accepted

## Context

A project's files were kept in the shared storage (SeaweedFS or Garage in the Plex Commons) or in a pod of its own. Both use the server's disk, so uploads are limited by it and can fill it for every other app. Services hosted elsewhere were already possible (`managed` in `.larakube.json`), but for storage that meant typing each setting by hand, with no check, no copy of the files, and the old storage login still overriding the new key.

## Decision

1. **`storage:connect <environment>` is the one way to do it**, for any S3-compatible storage: Cloudflare R2, Amazon S3, Backblaze B2, DigitalOcean Spaces. It is not tied to a framework: every framework's S3 storage reads the same `AWS_*` settings.
2. **The bucket is tried from the server first,** by writing, reading and deleting a small file. If that fails, nothing changes.
3. **Files go straight from one storage to the other,** from a short-lived rclone pod in the app's namespace. They never touch the server's disk, so a full server can still move them off. Keys reach the pod on stdin.
4. **Nothing is deleted.** Running the command again copies what was saved in the old storage since, and never replaces a newer file. `plex:leave <environment> --service=storage` deletes the old copy when the owner asks.
5. **The project keeps its storage driver,** listed in `managed` and not in `plex`. The driver still runs locally.
6. **The key is a setting of the app,** in `.env.<environment>` and sent by `dotenv:push`, which then removes the shared storage's `storage-login` Secret. Pods load that Secret last, so it would otherwise win.

## Consequences

- `plex:join` leaves files in their outside bucket unless the storage is named with `--service`.
- Links to files need a public address of the bucket (`--public-url`). Without one the bucket is private and files open through signed links.
- Addresses already saved in an app's database keep pointing at the old storage until it is deleted.
- Backups of the server don't include files in an outside bucket.
- Cloudflare R2 has no per-file access setting. An upload marked public is accepted and the mark ignored; reading or changing a file's visibility afterwards (`getVisibility`, `setVisibility`) fails. Public files come from the bucket's public address.
- Cloudflare R2 refuses uploads from the AWS SDKs for Java and .NET until the app's code turns off chunked uploads or payload signing. Settings can't do it, so `storage:connect` says which one.
