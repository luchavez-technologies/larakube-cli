# 0066. A project can run extra always-on services beside its app

- **Status:** Accepted
- **Deciders:** James Carlo Luchavez

## Context

A project's manifests are generated from its project file, and the generator knew only the app's own
parts (web, workers, the scheduler, Reverb) and its bundled services. A project that also needs a small
standing service from an image somebody else builds had no way to say so. The first case is LaraKube
Cloud itself, which needs `larakube-bridge` beside it in local, staging and production.

A hand-kept manifest in each overlay was the other choice. It would be the only file the generator does
not own, it would drift between environments, and every later project with the same need would repeat it.

## Decision

The project file gains `services`, a list written only by `larakube service:add` and
`larakube service:remove` (`service:list` shows it). An entry is a name, an image, a port, whether it is
public, an optional health path, settings, secrets, an optional Kubernetes account, copies and a memory
limit.

- Each service becomes `overlays/<env>/service-<name>.yaml` in every environment: a Deployment and a
  Service, plus an Ingress when it is public. It is rendered for every framework, after the framework's
  own manifests.
- A public service answers at `<name>.<project>.<tld>` in local and `<name>-<web host>` on a cloud
  environment, or at `hosts.<name>` when that is set. A cloud environment with no address of its own
  gets no Ingress, since an Ingress without a host takes every request. TLS follows the app's own route.
- Settings are written into the manifest, so they are not for secret values. `{host}`, `{namespace}` and
  `{service_host}` in a setting are filled in for each environment.
- A secret is a variable name and a key in the app's own Secret (`laravel-secrets` or `app-secrets`). The
  manifest holds only that reference (ADR 0018); the value arrives the way the app's do (ADR 0041).
- The pod gets no Kubernetes token unless the entry names an account. The account, and anything it may
  do, is not generated: it must already exist.
- The image runs as it is published. It is never built, tagged or rolled by the project's deploy; to
  change it, run `service:add` again with the new tag.

## Consequences

- An extra service is declared once and is the same shape in every environment.
- Access in another namespace cannot come from the overlay: kustomize rewrites every namespace to the
  environment's, and the deploy credential cannot create roles. Whoever owns that other namespace
  grants it. For LaraKube Cloud's bridge that is Cloud's own engine install script.
- The CI deploy applies an extra service with the infrastructure documents, before the app, and does
  not wait for it or roll it back.
- `service:remove` deletes the generated files. A copy already running keeps running until it is
  deleted in that environment, because applying manifests removes nothing.
- A service is not a place for the app's own code. A part of the app that needs its own process is a
  feature of the framework, not an entry here.
- ADR 0064 stays as written for the runner-Job terminal. A service declared this way is how its
  "gateway can replace this command" note is carried out for LaraKube Cloud.
