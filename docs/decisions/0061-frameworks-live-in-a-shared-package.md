# 0061: Frameworks Live in a Shared Package

**Status:** Accepted

## Context

What the LaraKube CLI knows about each framework lived in `AppFramework`: about 40 methods (label, scaffold command, dev image and ports, health path, container port, supported drivers, public env prefixes, detection) plus a Dockerfile view per framework. LaraKube Cloud is about to create projects and open workspaces itself (Cloud plan `cloud-projects-and-workspaces.md`), so it needs the same answers. Asking the CLI at runtime would make Cloud start a runner Job to learn what a framework is, and copying the answers into Cloud would make two lists that drift.

Two shapes were weighed:

- **Cloud publishes frameworks as signed packages that the CLI downloads and caches,** like catalog apps. It keeps framework files out of the public CLI, but a first `larakube new` would need Cloud.
- **A shared Composer package that both require,** like `larakube/app-schema`. Frameworks are free and already public in the CLI, so publishing them in a package gives nothing away, and `larakube new` keeps working offline.

## Decision

1. **Framework definitions live in `larakube/frameworks`,** one folder per framework: `framework.yaml` (the data `AppFramework` answered) and `dockerfile.blade.php`. The LaraKube CLI and LaraKube Cloud both require it.
2. **`AppFramework` reads a moved framework through `definition()`.** Each method returns the definition's answer first; the match arms that remain belong to frameworks not yet moved. Logic that is more than data (crate features, scaffolding questions) stays in the CLI and keys off the enum case.
3. **Each framework moves whole:** its enum arms, Dockerfile view and data go in one change, with no copy left in the CLI.
4. **Laravel Rust moves first,** as the spike that proves the package works in the CLI, its phar build and Cloud.
   Laravel Go, then Laravel PHP and Statamic, followed. In the package now: Laravel, Laravel Go, Laravel Rust, Statamic. Still in `AppFramework`: WordPress, Next.js, NestJS, AdonisJS, Django, FastAPI, Spring Boot, .NET, Astro, Vite, Docusaurus.
5. **ADR 0042 still holds:** `publicEnvPrefixes()` reads the definition, and the one classifier stays the only reader of prefixes.
7. **New framework work goes into the package.** A framework still in `AppFramework` moves before it gains anything new; nothing is added to the enum's match arms.
8. **A template takes plain values.** The PHP Dockerfile is rendered from what `PhpDockerfile` passes it (PHP version, server, extensions, and so on), so the package never names a class of the CLI. A framework built the same way as another names it in `deploy.dockerfile`: Statamic is built from Laravel's template, and WordPress, which has not moved yet, is rendered from it by the CLI.
6. **Apps are unchanged:** app templates stay Cloud-only (they are Cloud's value); only frameworks move to the shared package.

## Consequences

- Cloud can list frameworks, their starter options and dev settings without the CLI.
- A framework change is a package release plus a dependency bump in the CLI and Cloud.
- Laravel Zero discovers no package providers, so the CLI lists `FrameworksServiceProvider` in `bootstrap/providers.php`.
- When every framework has moved, `AppFramework` keeps only its cases, and can then be replaced by the package's registry.
- Fallback, if the shared package stops fitting (e.g. the phar build cannot carry it): Cloud publishes framework packages and the CLI downloads and caches them, as with catalog apps.
