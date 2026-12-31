# 0074. An owner can size each part of an app

## Status

Accepted

## Context

A store package sets how much memory and processor time its parts may use, and the same numbers go to a 2-core server and a 16-core one. Builds that suit one server can take all of another. The only ways to change them were an install setting written into one package, which every package would have to repeat, or editing the cluster by hand, which the next update undoes.

`resources` sizes a project's own parts and `plex:resources` sizes the shared services. Nothing sized an app from the store.

## Decision

- `app:resources` shows each part of an installed app with what it uses and may use. `app:resources:set` changes one. LaraKube Cloud runs `cloud:apps:resources` and `cloud:apps:resources:set`, which do the same.
- A part is one container of a Deployment or StatefulSet, named `<workload>/<container>` without the instance, so its name is the same on every server.
- The owner's limits are kept in the install's own record, under `limits`. The renderer lays them over the package's manifests, so every update keeps them, and no package has to know about them. A limit for a part a newer version no longer has is ignored.
- Setting a limit changes only the sizes on the running workload. What a part reserves is lowered when it is above the new limit. A part that reserved nothing gets a small reservation, because Kubernetes would otherwise reserve the whole limit.
- A part that does not come back gets its earlier limits again, and nothing is saved.
- A limit can't be above the largest server, or above the plan of a rented space.
- A move carries the owner's limits to the new server. One that does not fit there is left out, and the move goes on.
- Plex Commons keeps `plex:resources`.

## Consequences

- A package should not offer its limits as install settings.
- Setting a limit restarts the part it is for.
- A package that computes a setting from its memory limit does not see the owner's.
