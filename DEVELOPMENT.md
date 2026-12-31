# AzGuard — Development

The monorepo uses a sibling Packman checkout for its Composer path repository. Before running Composer, clone Packman beside AzGuard with `git clone --branch v0.1.2 https://github.com/axiomasoft/packman.git ../packman` (CI pins commit `909b7472e57af20eb65e85bbc7434a2c912655bb`).

## Layout

This monorepo develops AzGuard 2.0, with `2.0.0-rc.1` planned before `2.0.0`. Nothing is published yet; see
[RELEASING.md](RELEASING.md#versioning) for the qualification required before choosing a release SHA.

| Path | What it is |
|---|---|
| `packages/core` | `axiomasoft/azguard`, namespace `AzGuard\` (the core) |
| `packages/filament` | `axiomasoft/azguard-filament`, namespace `AzGuard\Filament\` |
| `tests/` | Pest suites `Arch`, `Unit`, `Feature`, `Regression` on Orchestra Testbench |

## Local development

Test the package against a real Laravel app via a path repository.

```json
// the consuming app's composer.json
"repositories": [
    {
        "type": "path",
        "url": "../azguard/packages/core",
        "options": { "symlink": true }
    }
],
"require": {
    "axiomasoft/azguard": "@dev"
}
```

Mount or symlink the package directory into the app, then `composer update`.

## Development dependency lock

The root `composer.lock` records the PHP 8.5 / Laravel 13 development graph.
Use PHP 8.5 for locked commands and put it first on `PATH` for their child processes.
Use `composer install` without updating the lock for locked CI, analysis,
and release tooling; changes to that graph should be reviewed with
the lock. This lock belongs to the monorepo and is excluded from archives; it
does not constrain applications consuming either library.

The supported PHP and Laravel pair matrix has a different purpose: it tests
the dependency envelope with both `--prefer-lowest` and latest resolution.
Run each resolution with `composer update` in a disposable checkout, and
retain its resolved lock as evidence for that lane. Do not replace the root
development lock with a matrix result or ignore platform requirements.

## Quality commands

### Qualification preflight

Before a qualification command, run `APP_ENV=testing DB_CONNECTION=sqlite
DB_DATABASE=:memory: QUALIFICATION_SOURCE_SHA=$(git rev-parse HEAD)
bin/qualification-preflight.sh` from a clean checkout. The command inspects
prerequisites, applies SQLite migrations only in memory, opens read-only server
and Redis probes when requested, and writes `build/qualification/preflight.json` atomically. Preserve that
report as baseline evidence separately from the final qualification logs. A
zero exit applies only to this checked environment; rerun after changing the
checkout, runtime or target. It does not run the qualification tests. Its v1 JSON
contains the source identity, tool observations and individual passed, failed
or unavailable checks; neither unavailable nor failed is evidence of success.

When unset, the test environment and SQLite defaults come from `phpunit.xml`;
an explicit source SHA is checked against HEAD. A changed PHPUnit target default
fails closed. Dirty state and paths are recorded and fail the worktree check;
a dirty tree cannot produce a passed baseline. Coverage may use PATH PHP or
`php8.4` fallback in `bin/coverage-driver.sh`, as in the coverage gate; its reported binary is separate from the
PATH PHP used for the target probes. The selected coverage binary must also load
the requested database driver and, for a Redis lane, the Redis extension; otherwise
the coverage check fails even when the PATH PHP target probes pass.
`--read-only` explicitly selects this same
inspection mode; it does not disable the isolated memory migration probe.
SQLite migration readiness runs both package migrations against an isolated
in-memory Testbench connection. Server targets require a healthy Compose
service on a local Unix-socket Docker endpoint, a matching loopback port, disposable tmpfs,
and a successful connection to the exact serial or worker test database.
Preflight pins `docker-compose.yml` explicitly and requires its path and resolved
service hash to match the running container's Compose labels. Extra Compose files,
missing ownership labels and persistent mounts masking data tmpfs are refused.
Server migration readiness separately checks the migration ledger and required
table names on the TestCase target and default schema; this is not column-level
schema validation and does not qualify a host application's custom connection.
It does not run migrations there. Replica checks
require both owned Compose volumes, the same PostgreSQL system identifier and
a streaming WAL receiver connected to the inspected primary;
their migration ledger and required tables must be present on both nodes.
These observations do not replace the guards at the actual test boundary.
For the Redis lane set `QUALIFICATION_REDIS=1`: the preflight checks the owned
service and project-owned `redis_data` volume, a read-only PING and an empty qualification namespace in database 15.
Redis deliberately keeps this named volume; an arbitrary persistent bind is not accepted.
`QUALIFICATION_REDIS` and `AUTHORITY_REPLICA_TEST` accept `1` to enable a lane,
`0` or unset to disable it; other values fail the environment check.
The test generates and checks its own random namespace before use. A supplied
`REDIS_PREFIX` must match the dedicated qualification format and be empty; it
is not the prefix generated by the Redis test.
The orchestration memory and project launcher are recorded as unavailable;
an installed router may be used. This report is not a final qualification.
Consumers of the v1 report should inspect individual statuses and the schema
identifier, and retain the report alongside actual command logs and exit codes.
The format contract and compatibility example are
`bin/qualification-preflight-format.json` and
`bin/qualification-preflight-compat.json`; check consumers against them when
upgrading the report format.

| Command | Tool | Description |
|---|---|---|
| `composer test` | Pest | The SQLite lane: every test except `engines`, `redis`, `replica` and `extended` |
| `composer test:parallel` | Pest / ParaTest | The SQLite lane on 4 workers, random order intact |
| `composer test:changed` | Pest | Only the zones a change touches and the zones that use them, see [tests/README.md](tests/README.md) |
| `composer test:db -- <driver>` | Pest / ParaTest | The database lane on `pgsql`, `mysql` or `mariadb` (`--parallel[=N]`, `--full`, `--engines`, `--zone=`) |
| `composer test:extended` | Pest | The scale tests that nightly CI and a release run |
| `composer test:types` | Pest | Type-coverage gate (min 98%) |
| `composer analyse` | PHPStan / Larastan | Static analysis (level 9, no baseline) |
| `composer lint` / `lint:check` | Pint | Fix / check code style |
| `composer refactor` / `refactor:check` | Rector | Apply / preview refactorings |
| `composer check:coverage` | Pest / pcov or Xdebug | Line-coverage gate (`--min=85`) |
| `composer bench` | — | Benchmarks of the public API, see `docs/advanced/performance.md` |
| `composer bench:load` | — | Load bench with concurrent workers, see `bench/README.md` |
| `composer api:manifest` / `api:check` | — | Regenerate / check the supported-surface manifests (`api-manifest.json` of each package) |
| `composer api:compat` | — | Compare the manifests and format fixtures with the compatibility baseline (see [RELEASING.md](RELEASING.md#compatibility-baseline)) |
| `composer check` | — | Run the local gates: style, analysis, refactor, API manifest and compatibility, types, tests, coverage |
| `composer fix` | — | Auto-fix style and apply refactorings |

Coverage runs four workers with a fresh process for each test file (`--max-batch-size=1`). Reusing workers produced
incomplete line capture despite a complete passing test inventory; file isolation restores the captured lines while
retaining the 85% gate and all assertions. The ordinary SQLite lane keeps its faster long-lived workers.

Feature tests use an in-memory SQLite database, so the `pdo_sqlite` /
`sqlite3` PHP extensions must be enabled.

`composer test:parallel` keeps Pest's random execution order and passes the
same 1G memory limit to every ParaTest worker. Tests are routed by zone and by
lane; [tests/README.md](tests/README.md) has the zone map and the lane rules.

## Local database matrix

`composer test` runs against SQLite `:memory:` by default and excludes the
`engines`, `redis` and `replica` groups. Those require their dedicated test services;
excluding them does not qualify those backends. To exercise the
package against real database engines (Postgres 18, MySQL 9.7, and the optional local MariaDB 10.11) and Redis, bring
up the local stand:

The repository's `docker-compose.yml` runs PostgreSQL 18, MySQL 9.7 and MariaDB 10.11 as disposable
test databases on tmpfs, with a 2 GiB limit each. Crash durability is deliberately disabled;
data disappears when a database container stops. Test schemas are still dropped and migrated
before each test. Redis and the real PostgreSQL replica profile retain persistent volumes.

The CI database matrix starts only its selected engine through the same Compose file, with the
same tmpfs and durability flags. It caches Composer downloads and still installs dependencies on every job.

```bash
cp .env.example .env   # adjust credentials if needed
make up                # docker compose up -d, waits for services to report healthy
make ps                # check status
make down               # stop and remove the stand
```

`docker-compose.yml` defines four default services — `postgres` (Postgres 18), `mysql`
(MySQL 9.7), `mariadb` (MariaDB 10.11, local only), `redis` (Redis 7) — each with a healthcheck.
The three test databases store data on tmpfs (a 2 GiB limit per service); Redis keeps its named volume.
These database containers deliberately disable crash durability: PostgreSQL disables `fsync`,
`synchronous_commit` and `full_page_writes`; MySQL disables binlog, commit-time log flushing and
doublewrite, with `O_DIRECT_NO_FSYNC`; MariaDB disables binlog, commit-time log flushing and doublewrite.
Their data disappears on stop/restart, and the image entrypoints recreate `azguard_test` on startup.
Use this stand only for tests. Versions, charset, collation, SQL modes and test isolation are unchanged.
The `authority-replica` profile adds an isolated
Postgres primary and replica for the [replica qualification](tests/Engines/Support/replica-README.md). Ports
are published on `127.0.0.1` only; credentials come from `.env`, never
hardcoded in the compose file. The database names default to `azguard_test`
(`.env.example`), keeping the invariant that test database names end in `_test`.

With the stand up, run the database lane against a real engine with
`composer test:db -- pgsql|mysql|mariadb`. The lane is the tests whose result depends on the engine (group
`database`: storage, database sources, the change pipeline, SQL visibility, directories, parity, contracts); the
rest of the suite runs once on SQLite (`composer test`). The lane switches `DB_CONNECTION` and otherwise shares
`tests/TestCase.php`'s env-driven connection config with the sqlite default. CI runs sqlite (`tests.yml` main job),
the PostgreSQL and MySQL lanes on Laravel 13 (`test-db-matrix` job) and a dedicated Redis lane (`test-redis`) on
every push/PR; the scale tests and all parity seeds run nightly (`tests-nightly.yml`). **All lanes are required for
merge** — sqlite alone self-skips database-specific code, and array-store tests do not prove cross-process Redis
lock behaviour.

On hosts with existing PostgreSQL/MySQL servers, export `PGSQL_PORT=55432 MYSQL_PORT=53306`
before **both** Compose and test commands (MariaDB defaults to 3307). Before recreating any database
service, check `pgrep -af 'composer test|vendor/bin/pest'` and wait for active runs to finish.
To apply the tmpfs configuration to an existing stand:

```bash
export PGSQL_PORT=55432 MYSQL_PORT=53306
docker compose up -d --force-recreate --wait postgres mysql mariadb
```

The old `azguard_pgsql_data`, `azguard_mysql_data` and `azguard_mariadb_data` volumes remain on disk;
Compose no longer attaches them. Their deletion is a separate owner action.
In CI each database-matrix job starts only its selected service through
`docker compose up -d --wait --wait-timeout 120`. The same Compose file supplies bounded tmpfs,
durability flags, credentials and healthchecks locally and in CI. This avoids service-command
compatibility issues and keeps one database configuration. Service logs are captured and the
selected database is stopped even when tests fail.
The matrix caches only Composer's downloaded archives, keyed by the Composer manifests and
lockfiles; the matrix re-resolves with `composer update` because it is a version-range job.
The root `composer.lock` is the development and release lock: non-range CI jobs use
`composer install`, packages never ship it, and range jobs (`laravel`, `stability` matrices) re-resolve.
The real-replica profile retains its persistent storage and WAL settings.

### Parallel database runs

Tests still drop and migrate the schema before each server-backed test. Replacing that with a single
migration and truncation is rejected: tests create their own tables, and MySQL DDL implicitly commits.
Avoid the DDL in a test that does not need a schema (`tests/Feature/Storage/DirectWritesTest.php` binds its models
without one): on a server it is the largest cost of a test.

`composer test:db -- <driver> --parallel[=N]` runs N ParaTest workers (4 by default, 8 in CI). Each worker uses its
own database `azguard_<N>_test` (`tests/Support/TestDatabase.php`), so workers never drop each other's tables; the
compose stand creates 16 of them on first start (`TEST_DATABASE_WORKERS`, `docker/initdb`). On an existing server
create one database per worker yourself (a missing one fails with the exact statement to run). More than about 8
workers gain little: the longest file bounds the run and every worker slows the others. The engine tests (races on
one database, replication) never run in parallel: `composer test:db -- <driver> --engines`.

The database lane runs parity seeds 1 and 2 (`PARITY_SEEDS`); `--full` runs all eight, as nightly CI does. The
guarded ledger of unsupported cases is compared only by a run with every seed, which the SQLite lane is.

With Redis up (`make up`), run the qualification bundle:

```bash
REDIS_HOST=127.0.0.1 REDIS_PORT="${REDIS_PORT:-6379}" composer test:redis
```

The lane uses `--fail-on-skipped`; missing `ext-redis` or an unreachable service
is a hard failure, not a silent pass.

## Conventions

- `declare(strict_types=1)` in every PHP file; PHPStan level 9; Pest 4.
- Permission references support enum cases and validated names; roles are PHP
  classes with stable keys declared by `#[Role]` or `key()`.
- Role definitions live in the panel catalog. The database stores assignments
  in `role_grants`, partitioned by panel, tenant, subject, scope and origin;
  there is no role-definition table or DB-only role.

## Git workflow

Branch from `main` (`feat/…`, `fix/…`), keep the suite green (`composer check`),
and open a Pull Request to `main`. Commits follow Conventional Commits.
