# 0068. The visit log holds no visitor address

## Status

Accepted

## Context

Traefik's access log is on for every cluster LaraKube sets up, so an owner can see what reached the
server and with what result. In its default form each line starts with the visitor's IP address.

That log is the pod's output. Kubernetes keeps it by size, not by age, and drops it when the pod is
replaced. Nobody can say how long a line stays: hours on a busy server, months on a quiet one. An app
owner who must state a retention period for personal data in a privacy policy has no number to give, and
on a shared server one renter's visitors sit in a log the server's owner reads.

Two ways to give a number were weighed: a nightly job that deletes old lines, which fights how
Kubernetes stores pod output, and a log store with a retention rule, which costs memory on a server that
several renters share.

## Decision

The visit log stays on and holds no visitor address.

- The log is written as JSON, the format in which Traefik lets fields be left out.
- `ClientAddr`, `ClientHost` and `ClientPort` are dropped.
- Request headers are not logged. That is Traefik's default for JSON and it is left alone, because
  `X-Forwarded-For` and `X-Real-Ip` would carry the address back in.
- All three templates do this: `traefik-install`, `traefik-cloud` and `traefik-managed`.

Apps are not affected. Traefik still passes the visitor's address on to the app in the forwarded
headers, so an app's own rate limits, audit trail and logs work as before, under that app's own policy.

## Consequences

- With no address in it, the visit log needs no retention period for a privacy policy to state.
- An owner chasing abuse can no longer read addresses from Traefik's log. The app's own log, or the
  firewall or load balancer in front of the server, is where to look.
- Anything that read the log as Common Log Format lines must read JSON. Nothing in LaraKube did.
- A server set up before this keeps its old log until Traefik is applied again from the new template.
- The request path is still logged, and a path or query string can hold personal data an app put there.
  That is the app's to avoid.
