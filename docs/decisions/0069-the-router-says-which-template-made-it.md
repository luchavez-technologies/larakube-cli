# 0069. The router says which template made it

## Status

Accepted

## Context

A cluster's router (Traefik) is set up once, when the server is. Its template changes between releases:
a new image, a new flag, a change to what it may read. `traefik:setup <environment>` applies the
template again, but nothing said whether a cluster needed that. Comparing the image is not enough: the
change that took visitor addresses out of the visit log (ADR 0068) kept the same image.

LaraKube Cloud needs to offer the update to the owner of a server without them knowing any of this.

## Decision

Each Traefik template stamps the router's Deployment with `larakube.io/router-revision`, a short
fingerprint of that template's own source and the pinned image.

- `RouterRevision::of($view)` computes it, and the templates call it, so it changes with any edit to a
  template and needs no number bumped by hand.
- A router is up to date when its image is the pinned one and its fingerprint is one this release
  ships. All three templates count, because a cluster may be single-node, managed or local.
- A router with no fingerprint was set up before this and reads as behind, which is true: it lacks at
  least the visit-log change.
- `cloud:router:status` reports this for LaraKube Cloud and changes nothing. `cloud:router:update` runs
  `traefik:setup` against the cluster and then checks the router is up to date before it reports
  success. It does not set a router up on a cluster that has none; that is provisioning's job.

## Consequences

- Editing a comment in a template changes its fingerprint, so every cluster reads as behind after that
  release. Applying it again is safe and cheap, and that is the price of not relying on someone
  remembering to bump a number.
- Updating restarts the router, so every app on the cluster is unreachable for a few seconds. The
  caller says so before it starts.
- The fingerprint says which template made the router, not that its inputs are current. A changed
  certificate email or trusted proxy range is still applied by the commands that own those settings.
