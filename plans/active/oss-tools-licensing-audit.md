# LaraKube CLI — OSS Tooling Licensing Audit

**Status:** 🟡 PARTIAL — verified 2026-08-08: the Redis→Valkey swap is done (`CacheDriver::REDIS` resolves to `valkey/valkey:8.0-alpine`; the Commons workload is still *named* `redis` on `larakube-159.89.205.239`, which is cosmetic). Open item: MinIO's post-console-removal pin.

> **Purpose:** one place to verify every open-source tool LaraKube CLI bundles
> or automates the deployment of — already-shipped and planned — is safe to
> profit from as part of a paid product. Share with the team for review.
> **Not legal advice.** Two items below (Redis, MinIO) warrant a real lawyer's
> eye; everything else is low-risk based on the license text + how LaraKube
> actually uses it (deploy the stock upstream image into the *customer's own*
> cluster, unmodified — never fork/rebrand the tool's own source).

## ⚠️ Action needed — 2 items, ranked

### 1. Redis is pinned to a non-open-source release (`app/Enums/CacheDriver.php:179` → `redis:7.4`)

Redis relicensed away from BSD-3-Clause in March 2024. The version timeline:

| Redis version | License |
| :--- | :--- |
| ≤ 7.2.x | BSD-3-Clause (permissive, no issue) |
| **7.4.x – 7.8.x** (**current pin**) | **Dual RSALv2 / SSPLv1** — source-available, not OSI-approved. RSALv2 explicitly **prohibits building a competing product**; SSPL restricts offering it as a managed service. |
| ≥ 8.0 (May 2025+) | Back to real open source — AGPLv3 (OSI-approved), or still SSPLv1/RSALv2 by choice |

`redis:7.4` sits squarely in the restrictive window. **Recommendation:** bump
the pin to `redis:8.0`+ (AGPLv3 — same "unmodified deployment is fine" rule
as Grafana/Loki/Vaultwarden applies), **or** switch the default image to
**Valkey** (`valkey/valkey`) — the Linux Foundation's BSD-3-Clause fork,
backed by AWS/Google Cloud/Oracle, fully wire-protocol compatible with Redis,
zero licensing ambiguity. Same applies to `RedisInsight` (`redis/redisinsight:latest`
in `CompanionDriver.php:38`) — confirmed **SSPL**-licensed.

### 2. MinIO is pinned to a release after its Community Edition was gutted (`app/Enums/StorageDriver.php:79` → `RELEASE.2025-09-07T16-13-09Z`)

Timeline: in March 2025 MinIO stripped the web-based admin Console (policies,
real-time monitoring, replication controls) out of the AGPLv3 Community
Edition, reserving it for the commercial "AIStor" product (~$96k/yr). Users
were already complaining by June 2025. By December 2025 the project entered
maintenance mode, and **the GitHub repo was archived in February 2026 and
again in April 2026.**

The pinned release (Sept 2025) is **after** the Console removal — so
whatever LaraKube's bundled MinIO companion console currently does, it's
likely CLI-only (`mc`) under the hood, not the removed web GUI. This is a
**product-functionality risk as much as a licensing one**, and the project's
archived status means no further security patches upstream. **Recommendation:**
verify what the current MinIO companion actually renders today, and evaluate
defaulting new `StorageDriver::MINIO` installs to **SeaweedFS** (Apache 2.0,
actively maintained, no console-removal drama) or **Garage** (AGPLv3, same
"unmodified = fine" rule, purpose-built for small self-hosted deployments) —
both already exist as `StorageDriver` cases.

## Full inventory

### Already shipped

| Feature | Tool | License | Verdict |
| :--- | :--- | :--- | :--- |
| `monitor:init` | Prometheus | Apache 2.0 | ✅ Clean |
| `monitor:init` | kube-state-metrics | Apache 2.0 | ✅ Clean |
| `monitor:init` | Promtail | Apache 2.0 | ✅ Clean |
| `monitor:init` | Loki | AGPL-3.0 | ✅ Clean — unmodified deploy only |
| `monitor:init` | Grafana | AGPL-3.0 | ✅ Clean — unmodified deploy only |
| `DatabaseDriver::MYSQL` | MySQL 8.4 | GPL-2.0 (Oracle, FOSS exception) | ✅ Clean — distribution-triggered only, not network use |
| `DatabaseDriver::MARIADB` | MariaDB 11.8 | GPL-2.0 | ✅ Clean |
| `DatabaseDriver::POSTGRESQL` | PostgreSQL 17.9 | PostgreSQL License (permissive) | ✅ Clean |
| `DatabaseDriver::MONGODB` | MongoDB 7.0 | **SSPL** | ⚠️ See callout below — likely fine for this deployment model, but flag for legal review |
| `DatabaseDriver::SQLITE` | SQLite | Public domain | ✅ Clean |
| `CacheDriver::REDIS` | Redis 7.4 | **RSALv2 / SSPLv1** | 🔴 **Action needed — see §1 above** |
| `CacheDriver::MEMCACHED` | Memcached | BSD | ✅ Clean |
| `ScoutDriver::MEILISEARCH` | Meilisearch | MIT | ✅ Clean |
| `ScoutDriver::TYPESENSE` | Typesense 27.1 | GPL-3.0 | ✅ Clean — vendor confirms self-hosted commercial use is fine; GPL triggers only on distributing modified server code |
| `StorageDriver::MINIO` | MinIO (Sept 2025 release) | AGPL-3.0 | 🔴 **Action needed — see §2 above** |
| `StorageDriver::SEAWEEDFS` | SeaweedFS | Apache 2.0 | ✅ Clean |
| `StorageDriver::GARAGE` | Garage | AGPL-3.0 | ✅ Clean — unmodified deploy only |
| `CompanionDriver::ADMINER` | Adminer | Apache 2.0 / GPL-2.0 (dual) | ✅ Clean |
| `CompanionDriver::PHPMYADMIN` | phpMyAdmin | GPL-2.0 | ✅ Clean |
| `CompanionDriver::PGADMIN` | pgAdmin4 | PostgreSQL License (permissive) | ✅ Clean |
| `CompanionDriver::REDISINSIGHT` | RedisInsight | **SSPL** | ⚠️ Same family as Redis — see §1 |
| `CompanionDriver::MONGO_EXPRESS` | Mongo Express | MIT | ✅ Clean |
| Cluster base | k3s | Apache 2.0 | ✅ Clean |
| Cluster base | Traefik | MIT | ✅ Clean |

### Planned (this roadmap)

| Command | Tool | License | Verdict |
| :--- | :--- | :--- | :--- |
| `password:init` | Vaultwarden | AGPL-3.0 | ✅ Clean — unmodified deploy only (`password-secrets-managers.md`) |
| `secrets:init` | Infisical | MIT core; `ee/` proprietary (unused) | ✅ Clean (`password-secrets-managers.md`) |
| `errors:init` | GlitchTip | MIT | ✅ Clean, no restrictions (`errors-init.md`) |
| `uptime:init` | Uptime Kuma | MIT | ✅ Clean, no restrictions (`paas-core-expansion.md` §C) |
| `git:init` | Gitea | MIT | ✅ Clean, no restrictions (`paas-core-expansion.md` §A). Note: the Forgejo fork exists over a 2022 governance dispute and moved to GPLv3+ in 2024 — irrelevant here since the plan targets Gitea itself, not Forgejo. |

## The license families at play

- **Permissive** (MIT / Apache 2.0 / BSD / PostgreSQL License / public domain)
  — no restrictions, ever. Most of the list.
- **AGPL-3.0** (Vaultwarden, Grafana, Loki, MinIO, Garage) — fine to
  commercialize **unmodified**. The disclosure obligation only fires if you
  modify the tool's own source and serve that modified version over a
  network — so keep all customization (branding, theming, config) at the
  LaraKube layer, never patch the tool's source.
- **GPL-2.0 / GPL-3.0** (MySQL, MariaDB, phpMyAdmin, Typesense) — narrower
  than AGPL: the copyleft clause triggers on **distributing modified binaries**,
  not on network use. Running the stock server as infrastructure a customer
  connects to is unaffected either way.
- **SSPL / RSALv2** (MongoDB, RedisInsight, Redis 7.4–7.8) — the newest and
  legally murkiest family, aimed specifically at companies **reselling the
  software's functionality as a service to third parties** (the scenario
  MongoDB Inc. designed SSPL to stop: cloud providers offering "MongoDB as a
  Service"). LaraKube's model — provisioning a dedicated instance per
  customer, inside *their own* cluster, for *their own* app — sits outside
  that trigger on a plain reading, since the customer isn't reselling access
  to further third parties. But MongoDB Inc. itself acknowledges compliance
  here "can require costly legal analysis," so this is the one family worth
  an actual lawyer's opinion rather than resting on this document's read.
  **Redis is the exception with a clean fix available** (§1) — no need to
  rely on the SSPL argument at all if the pin just moves to 8.0+ or Valkey.

## Sources

- [GlitchTip LICENSE](https://github.com/app-sre/glitchtip/blob/main/LICENSE)
- [Infisical LICENSE](https://github.com/Infisical/infisical/blob/main/LICENSE) · [Infisical Enterprise Edition docs](https://infisical.com/docs/self-hosting/ee)
- [Grafana Labs — Licensing](https://grafana.com/licensing/) · [Grafana/Loki/Tempo relicensing announcement](https://grafana.com/blog/2021/04/20/grafana-loki-tempo-relicensing-to-agplv3/)
- [kube-state-metrics LICENSE](https://github.com/kubernetes/kube-state-metrics/blob/main/LICENSE)
- [Uptime Kuma LICENSE](https://github.com/louislam/uptime-kuma/blob/master/LICENSE)
- [Gitea vs. Forgejo history — Wikipedia](https://en.wikipedia.org/wiki/Forgejo)
- [MongoDB SSPL FAQ](https://www.mongodb.com/legal/licensing/server-side-public-license/faq) · [SSPL text](https://www.mongodb.com/legal/licensing/server-side-public-license)
- [Redis Licenses page](https://redis.io/legal/licenses/) · [Redis License Timeline (BSD→SSPL→AGPL)](https://redisvsmemcached.com/redis-license-timeline/) · [Redis adopts dual source-available licensing](https://redis.io/blog/redis-adopts-dual-source-available-licensing/) · [Redis is AGPLv3 again](https://redis.io/blog/agplv3/)
- [RedisInsight LICENSE](https://github.com/RedisInsight/RedisInsight/blob/main/LICENSE)
- [MinIO users complain after admin UI removed — Blocks & Files](https://www.blocksandfiles.com/ai-ml/2025/06/19/minio-users-complain-after-admin-ui-removed-from-community-edition/1610856) · [MinIO steering users toward paid subscriptions — Linuxiac](https://linuxiac.com/minio-steering-users-toward-paid-subscriptions/) · [MinIO GitHub](https://github.com/minio/minio)
- [Typesense license discussion (issue #116)](https://github.com/typesense/typesense/issues/116)
- [Garage (Deuxfleurs) — GitHub mirror](https://github.com/deuxfleurs-org/garage)

## Related plan docs

- `plans/active/password-secrets-managers.md`
- `plans/active/errors-init.md`
- `plans/active/paas-core-expansion.md`
