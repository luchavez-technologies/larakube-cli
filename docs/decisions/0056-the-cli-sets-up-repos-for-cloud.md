# 0056. The LaraKube CLI sets up GitHub repos for LaraKube Cloud

**Status:** Accepted

## Context

LaraKube Cloud opens a pull request that turns an existing GitHub repo into a LaraKube app. The pull request needs `.larakube.json`, a production Dockerfile, a `.dockerignore`, a workflow that publishes the image, and for Laravel Rust the matching crate features. The CLI already generates most of these for `larakube init`. Cloud templating them itself would give the same app two generators that drift apart.

## Decision

1. **The CLI is the only generator.** `cloud:repo:questions` returns the questions with the answers a repo's files give. `cloud:repo:files` checks the answers and returns the files. Both use the code behind `larakube init`.
2. **They work on text.** Cloud reads the few files needed through its GitHub App and hands them over as one JSON file. The CLI writes them to a temporary folder and never runs any of it. Neither command touches a cluster.
3. **A choice the app can't run is refused with a reason.** A pull request can't run `composer require`, so a feature whose package is missing says which package to add.
4. **The workflow only builds and publishes.** It runs on version tags, pushes to the repo's own GHCR package with GitHub's built-in token, and attests the image. It holds no cluster access, unlike the `cloud:deploy` workflows.
5. **The same answers give the same files,** so asking again updates the open pull request only when something changed.

## Consequences

- The runner must allow both verbs before Cloud can use them.
- A new framework or question reaches Cloud with a runner release, not a Cloud change.
- The image build uses npm, so a repo without `package-lock.json` is told so before any pull request.
