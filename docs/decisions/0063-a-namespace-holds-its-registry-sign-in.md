# 0063. A namespace holds the sign-in for its private images

- **Status:** Accepted
- **Deciders:** James Carlo Luchavez

## Context

A team's own app can have a private image. GitHub's container registry accepts only a classic personal
access token for a pull; a GitHub App's token is refused. So the server needs a long-lived sign-in, and it
needs it again whenever a pod restarts on a node that no longer has the image.

An app package's manifests are signed and say nothing about who pulls them. A deploy from the repo's own CI
(ADR 0062) holds a deploy-only credential and should not need a registry password as well.

## Decision

- `app:install` and `app:update` take `--registry-login-file`, a JSON or YAML file with `registry`,
  `username` and `password`. `cloud:apps:install` and `cloud:apps:update` pass it through.
- The sign-in is saved in the app's namespace as the Secret `larakube-registry`
  (`kubernetes.io/dockerconfigjson`), keyed by the registry path, so sign-ins for several accounts sit
  side by side.
- The namespace's `default` ServiceAccount lists that Secret in `imagePullSecrets`. Every pod in the
  namespace pulls with it, and no manifest names it.
- Saving it is idempotent: an existing entry for the same registry path is replaced, others are kept, and
  the ServiceAccount is not listed twice.

## Consequences

- A package stays the same whether its image is public or private.
- A deploy from the repo's own CI carries no registry password: the namespace already has the sign-in.
- A renter's apps share one namespace, so they share its sign-ins. Those belong to the same renter.
- Replacing a token reaches a server on its next install or update that carries the file.
- Removing the app leaves the Secret, because other apps in the namespace may pull with it.
