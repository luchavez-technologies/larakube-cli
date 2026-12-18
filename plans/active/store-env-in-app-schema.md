# Store env keys in app-schema, no runner job for the store form

Spans app-schema, the LaraKube CLI and LaraKube Cloud. Design: ADR 0042, amendment "Shared store rules".

## Why

LaraKube Cloud's "Add to the store" form needs to know which `.env.example` keys a publisher decides, what an untouched key gets, and which keys are secrets. The first version asked the LaraKube CLI through a runner Job (`cloud:app:env`): a Kubernetes Job to read two files. Runner Jobs should only do work that builds or changes something.

The full classifier can't move: whether a key is LaraKube's comes from `ConfigData::getComponents()`, which walks every driver. The store's question is smaller: it depends only on the framework, the database engine, whether the app uses Redis and whether it uses storage.

## What moves to app-schema

1. `EnvSecrets`: the secret name patterns and the value checks (credentials in a URL, a PEM block, a service account key). The LaraKube CLI's `EnvKeyClassifier` calls them, so there is still one copy.
2. `StoreEnv`: the store key table and `plan(array $blueprint, array $example)`.
   - **framework:** per store framework, `forced` keys, `suggested` keys, secret keys (`DATABASE_URL` for frameworks that use it) and build prefixes;
   - **always:** keys every store package sets;
   - **database:** per engine; **redis**; **storage**.
   - `plan()` reads the blueprint fields the store needs (`framework`, `database(s)`, `cacheDriver(s)`, `queueDriver`, `objectStorage(s)`, `envKeys`) and answers per key: set by LaraKube Cloud, what it gets by default, whether it is secret, the framework's suggested value.

## LaraKube CLI

- `AppFramework::storeEnv()` reads its forced and suggested values from `StoreEnv`.
- `EnvKeyClassifier` uses `EnvSecrets` for name patterns and value checks.
- A conformance test runs every combination the store accepts (framework, engine, Redis by cache or queue, storage, `envKeys` overrides, build-prefixed keys) through both `AppPackage::envDefaults()` and `StoreEnv::plan()`, and fails on any difference. It also checks the build prefixes against `AppFramework::publicEnvPrefixes()`. A driver change that alters a store package's keys fails here until app-schema is updated.
- Remove `cloud:app:env`; remove it from the runner's allow-list and smoke test.

## LaraKube Cloud

- The store form calls `StoreEnv::plan()` on the version's snapshot while drawing the form. No operation, no waiting button.
- Remove `OperationType::ReadAppEnv`, its launcher branch, `RepoSetups::readEnv()` and the unpushed migration `000010` (roll it back on cloud.test first).

## Runner Job cap

`BuildQueue` already caps server builds (1 standard, 2 priority slots; Team and Business plans never wait behind Free). Extend it to every runner operation with a second pool of its own, larger slots, so installs never wait behind server builds.

## Testing

- app-schema: unit tests for `EnvSecrets` and `StoreEnv`; release a minor version.
- LaraKube CLI: the conformance test, then the full suite.
- Cloud: store-form tests on the shared plan, BuildQueue tests for the second pool, then the full suite.
