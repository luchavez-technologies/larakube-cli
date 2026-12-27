# 0067. Deploying from CI is a workflow of its own

- **Status:** Accepted
- **Deciders:** James Carlo Luchavez
- **Amends:** [0062](0062-an-install-can-deploy-from-its-own-ci.md), point 4

## Context

ADR 0062 put the deploy job inside the generated publish workflow. Turning deploying on or off therefore
meant writing that whole file again. A team that had edited its publish workflow (builds started by a
person only, actions named by commit, its own version check) got a pull request that put all of it back
to what LaraKube generates, and its own tests refused the pull request.

The same review found that the generated version step treated a version list it could not read as "no
versions yet" and picked `v0.0.1`, which publishes over a version that exists.

## Decision

1. **The deploy job lives in `.github/workflows/larakube-deploy.yml`.** It starts when the publish
   workflow finishes (`workflow_run`), for a successful run on the publishing branch. It waits for the
   publish workflow by the `name:` that file has in the repo.
2. **It finds what was published by itself.** The version is in the name of the publishing job
   (`Publish v1.2.3`, which LaraKube Cloud reads too); the image's digest is read from the registry for
   that version.
3. **Turning deploying on or off leaves the publish workflow alone.** LaraKube Cloud sends
   `keep_workflow` with the publish settings then, and `cloud:repo:files` writes the publish workflow
   only when the repo has none. Handing back reports the deploy workflow under `removed`.
4. **Every action the deploy workflow runs is named by its commit.**
5. **A version list that cannot be read stops the build.** The version step reads every page of the
   list, takes "no such package" as the first version, and stops on anything else.
6. **What the pull request adds under `.larakube/` is kept out of the image** by a line in the repo's
   `.dockerignore`.

## Consequences

- A repo whose publish workflow has no plain `name:`, or whose publishing job is not named
  `Publish v1.2.3`, cannot deploy itself; the command and the workflow say so.
- The deploy workflow runs from the default branch, as every `workflow_run` workflow does.
- The publish workflow's own actions stay on version tags. Naming them by commit means a new pull
  request for every action release, which is the team's choice to make in a file that is theirs.
- The pinned `actions/checkout` commit is updated in `CloudRepoFilesCommand::CHECKOUT`.
