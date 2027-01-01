# 0077: Each Address Gets Its Certificate the Way Its Domain Allows

**Status:** Accepted

## Context

Traefik had one Let's Encrypt resolver, `letsencrypt`. It used the HTTP challenge, or a DNS provider's challenge after `tls:init`. The DNS challenge only works for domains in the connected account, so connecting Cloudflare left every other domain on that server without a certificate. An app's owner may keep their domain at any provider, and the server's operator may have no access to it.

## Decision

1. **The router always has both resolvers.** `letsencrypt` uses the DNS provider when one is connected and HTTP when none is. `letsencrypt-http` always uses HTTP, which only needs the address to point at the server.
2. **`CertificateMethod` is the one place that picks.** It reads the domains the router's own credential can see. An app or project with any address outside them uses HTTP for all its addresses, because they share one setting.
3. **A DNS provider is never required.** `tls:init` no longer refuses a cluster that serves other domains. It still refuses when one of those is proxied through Cloudflare.
4. **A router set up by an earlier release has to be updated first.** Until then a new app on an outside domain stops before anything is created, and says so. Updating the router also corrects the addresses already on the cluster.
5. **A project's deploy workflow reads the choice** from the `larakube-deploy` ConfigMap in its namespace, written by `cloud:configure` and `dotenv:push`. The workflow holds no access to the router or the DNS provider.

## Consequences

- HTTP can't issue wildcard certificates, so those still need the DNS provider.
- When the account can't be read, an address keeps the method it has.
- A project set up earlier needs its workflow generated again (`cloud:configure <environment> --only=ci`) before it can use an outside domain on a server with a DNS provider.
