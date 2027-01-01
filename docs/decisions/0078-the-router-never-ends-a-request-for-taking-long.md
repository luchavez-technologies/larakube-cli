# 0078. The router never ends a request for taking long

## Status

Accepted

## Context

Traefik ends a request on HTTPS when its body isn't complete after 60 seconds. A connection that is
meant to stay open never completes its body. NetBird's devices keep two such connections, so their
signal connection was cut every minute and made again, and a device that wanted to connect in that
moment had to wait. An upload longer than a minute is cut the same way.

Measured with Traefik 3.7.19 and an HTTP/2 stream through it: cut after 60 seconds with
`INTERNAL_ERROR` as it was, still open after 150 seconds without the limit. NetBird's own setup
script turns the limit off too.

## Decision

All three router templates set `readTimeout=0` on the HTTPS entrypoint. The other limits stay: a
connection nobody uses is still closed, and port 80 only redirects, so it keeps its minute.

The limit can only be set for a whole entrypoint, not for one app, so it is off for every app.

## Consequences

- VPN connections stay up, and uploads may take as long as they need.
- A client that sends very slowly can hold a connection open. An app that minds sets its own limit.
- Every router reads as behind until it is updated, which restarts it (ADR 0069).
