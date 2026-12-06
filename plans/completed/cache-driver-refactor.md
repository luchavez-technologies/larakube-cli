# Cache Driver Refactor Plan

## Background
Currently, Redis is bundled within the `DatabaseDriver` enum. This makes it difficult to add other caching drivers like Memcached without creating confusing database configurations. Caching should be its own first-class architectural component.

## Objectives
1.  **Extract Redis**: Move Redis logic out of `DatabaseDriver.php` and into a new `CacheDriver` enum.
2.  **Add Memcached**: Implement Memcached support as a standard LaraKube component.
3.  **Update CLI**: Ensure `larakube new` and `larakube add` support the separate `--redis` and `--memcached` flags correctly.

## Implementation Steps

### Phase 1: New Enum Structure
- Create `App\Enums\CacheDriver`.
- Port Redis logic (manifests, environment variables, dependencies) from `DatabaseDriver`.
- Implement `Memcached` case with corresponding manifests and standard 11211 port.

### Phase 2: Refactor `DatabaseDriver`
- Remove `REDIS` case from `DatabaseDriver`.
- Update `ConfigData.php` to handle the new `CacheDriver` type.

### Phase 3: Manifest Templates
- Move `resources/views/k8s/redis/` to correspond with the new enum.
- Create `resources/views/k8s/memcached/` templates.

### Phase 4: CLI Integration
- Update `NewCommand` and `AddCommand` to include the new cache options.
- Update `ConfigData::resolveDependencies()` to ensure components like Horizon still correctly require Redis.

## Verification
- Run `larakube new test-app --redis` and verify cache configuration.
- Run `larakube new test-app --memcached` and verify connectivity.
