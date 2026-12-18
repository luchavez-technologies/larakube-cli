# 0058. `publish` is a reserved environment that never runs

**Status:** Accepted

## Context

LaraKube Cloud publishes community apps from a repo's `.larakube.json`. The store version needs its own resources, replicas and feature choices, but the publisher's staging and production environments describe the publisher's own servers. Reading one of those would tie the store version to a server it has nothing to do with, and would break when the publisher renames it.

## Decision

1. **`publish` is a reserved environment name.** It describes the version people install. Cloud reads it and no other environment.
2. **It holds five things:** `resources`, `replicas`, `excludeFeatures`, `registry` and `release`. Saving a blueprint drops anything else from it, so it can't hold a server, host, secret, or Plex Commons setting.
3. **It never runs.** `getEnvironments()` and `getCloudEnvironments()` leave it out, so overlays, deploy workflows and pickers never see it. A listener on the start of every command refuses it as an environment, which also covers commands added later. Only `resources` and `replicas` accept it.
4. **There is one, and it says where versions come from.** Without `release`, a version tag such as `v1.2.0` makes one. With `release.branch`, every push to that branch does, numbered after the latest version, and the workflow can also be run by hand with a number. Either way the workflow works without LaraKube Cloud. There's no environment per release channel.
5. **The image has its own name when it needs one.** `registry.image` names it, under the repo's owner. It's the repo's name unless the repo's own workflows already publish an image there; LaraKube Cloud then suggests another, so ours never overwrites theirs.
6. **`cloud:repo:files` adds it.** A new repo gets it with the rest of its blueprint. A repo that already has a blueprint gets the environment, plus the workflow, Dockerfile and `.dockerignore` it lacks. Files the repo has are kept, except that `.prettierignore` gains lines. When LaraKube Cloud passes the publisher's picks, it also writes them into an existing `publish` environment and writes the workflow again.

## Consequences

- New code that loops over environments should use `getEnvironments()`, never the keys of `$config->environments`.
- A project that already named an environment `publish` has to rename it.
- Framework, database and the main feature list are project-wide, so changing them changes the store version too.
