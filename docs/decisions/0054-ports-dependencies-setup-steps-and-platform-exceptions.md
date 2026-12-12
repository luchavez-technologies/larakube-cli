# 0054. Packages declare ports, app dependencies and setup steps; only platform packages get sandbox exceptions

**Status:** Accepted

## Context

ADR 0048 moves every app into signed packages, and ADR 0053 turns app-specific behaviour into generic package blocks. The built-ins still left (LiveKit, Grafana, Matrix, Stalwart, NetBird) need four things a package can't say today:

- **Public ports outside HTTP.** LiveKit's media ports, mail ports, Matrix's call relay, NetBird's UDP ports. Today the LaraKube CLI binds them with `hostPort` and opens the DigitalOcean firewall and UFW over SSH. That only works on a single VPS: managed clusters (GKE, EKS, AKS, DOKS) have no stable node address and firewalls we don't manage.
- **Another app.** Bulwark needs Stalwart's JMAP API, Matrix calls need LiveKit, and Outline can't create its first workspace without single sign-on (checked in Outline v1.13.0's email sign-in code: it only signs in existing users of an existing workspace).
- **Setup after install.** Stalwart's domains, DKIM keys and proxy trust are set through its own API once it is running.
- **Things the sandbox forbids.** Grafana's log collector runs on every node (a DaemonSet), reads the node's log files (`hostPath`) and reads the whole cluster (ClusterRole).

## Decision

1. **Ports are declared, not bound.** A package lists the public ports it needs (`ports:`: protocol, port, the component behind it). The installer picks how, from the cluster type:
   - **Single VPS:** `hostPort`, then the firewall is opened. LaraKube Cloud opens it through the provider's API; the CLI over SSH is the fallback when Cloud isn't the one installing.
   - **Managed cluster:** a `LoadBalancer` Service, with the provider's annotation where it needs one (AWS uses its Network Load Balancer for UDP). The cloud opens its own firewall for it.
   - **Port ranges** are refused on managed clusters, because a Service can't list a range. A package that needs one says so, and Cloud only offers it on VPS servers.
2. **Apps depend on capabilities, not on named apps.** `requires.app` names a `provides` kind (ADR 0048: `oidc_provider`, `jmap`, `sfu`, …) and whether it is hard or soft.
   - **Hard:** install is refused until something on the cluster provides it. Cloud says so before the install starts and offers the app that provides it, so the person installs Zitadel before Outline instead of watching Outline fail.
   - **Soft:** install goes ahead, and the wiring is offered once a provider exists.
   - Outline's `oidc.required: true` becomes the first hard dependency. The CLI's install-time refusal stays as the backstop.
3. **Setup steps are a list of HTTP calls, run by a Job in the package.** Each step names a method, a path and a body (with the usual placeholders), the auth (from the app's own Secret), and a guard that makes it safe to repeat ("skip when this GET already returns this"). Because the Job runs inside the cluster, setup doesn't need the CLI or Cloud, and an app keeps working if its owner leaves Cloud.
   - Configuration through env vars or files comes first; a setup step is for what an app only takes through its API.
   - Steps that carry a value from one response into the next call are out of scope until a second app needs it (NetBird's first account is the only case so far).
4. **Only platform packages get sandbox exceptions.** A package that provides a platform kind (ADR 0048, which also marks it critical) may ask for DaemonSets, read-only `hostPath`, and ClusterRoles, each listed in its `exceptions:` and approved by staff when the release is published. App packages keep today's sandbox unchanged. The monitoring stack moves in the platform split under this rule, so its version can be updated from the admin dashboard like any package.
5. **Cloud validates a release with the CLI's own rules before publishing.** Cloud's validator checks only safety today, so a mistake in a field the CLI understands is signed, published, and found at install. One set of rules serves both, the same reasoning as ADR 0042's single classifier.

## Consequences

- LiveKit, Matrix, Stalwart and NetBird can become packages once ports exist. LiveKit's `meet:wire` shrinks: its Matrix bridge and its one API key move inside the package, and `meet:wire` only points Synapse at it.
- Cloud needs the provider firewall calls for each provider it creates servers on, and must know whether a server is a VPS or a managed cluster (it already does).
- Some setups don't move cleanly. Sending mail on port 25 is blocked or throttled by default on the big managed clouds (to be checked against each provider's current docs before Stalwart is packaged), so Stalwart on a managed cluster sends through a relay, which `mail:relay` already supports.
- The admin release form takes `app.yaml` as text, so new fields need no new form fields. What it needs is the CLI's validation and a staff approval step for `exceptions:`.
