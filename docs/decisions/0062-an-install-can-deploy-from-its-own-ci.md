# 0062. An install can deploy from its own CI

- **Status:** Accepted
- **Deciders:** James Carlo Luchavez

## Context

LaraKube Cloud updates a team's own app after each build: it packages the version, signs it, and runs the
update through its runner. That stops when LaraKube Cloud is unavailable, and a team that leaves LaraKube Cloud
loses its automatic deploys. A renter on someone else's server has no cluster access of their own, so they
could not deploy any other way.

ADR 0060 already lets one kind of install take an unreleased package: one whose record says
`deploys_from: ci`.

## Decision

An install can be handed to the app's own CI, which then deploys every version it builds.

1. **A deploy-only credential.** `cluster:grant --deployer` makes a ServiceAccount, Role and RoleBinding in
   the install's own namespace. The Role is exactly what `app:update --path` needs: no `pods/exec`, no
   ServiceAccounts, no RBAC, nothing outside the namespace. It never reads the shared registry;
   `app:update --path --domain=<host>` falls back to the install's own saved record.
2. **Who updates an install is recorded.** `deploys_from` is `ci` or `cloud`, in the install's saved record
   and on its registry row. An install its own CI deploys refuses a release from anywhere else, so two
   updaters never undo each other.
3. **LaraKube Cloud can do the handover.** `cloud:apps:handover` makes the credential and marks the install;
   `cloud:apps:handback` removes the credential and gives the install back. LaraKube Cloud stores the
   kubeconfig as a CI secret in the app's repo and keeps no copy.
4. **The repo says it deploys itself.** The publish environment's `release.deploy` in `.larakube.json`
   (`DeployData`) names the install, the CI secret and the pinned LaraKube CLI release. The publish workflow
   renders a deploy job only when it is set, so writing the workflow again keeps the job.
5. **The workflow packages from the checkout.** `app:package` makes the package from `.larakube.json`,
   `.env.example` and `.larakube/release.json`, with the image digest the build step reported.
6. **The LaraKube CLI in CI is pinned.** The workflow downloads one release's Linux binary and checks its
   sha256, which is written into the workflow when it is generated.

## Consequences

- A renter's namespace holds all of that renter's apps, so a deploy-only credential made for one of them can
  also change the renter's other apps there. It reaches no other renter and nothing of the server owner's.
- A deploy from CI is not signed or recorded as a release. LaraKube Cloud shows such an install as deploying
  from its own CI and does not update it.
- A failed start is reported and the job fails; Kubernetes keeps the old pods until new ones are ready. The
  job does not roll back by itself.
- Updating the pinned LaraKube CLI means writing the workflow again.
