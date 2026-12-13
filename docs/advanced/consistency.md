# Consistency

This page lists what a decision guarantees about the authority it read, and what it does not. The design and its
sources are in `audits/2026-10-09-consistency-design.md`.

The [security and trust model](./security.md) names the trusted components, attacker capabilities and
SEC-01–SEC-09 proof obligations. The guarantees here assume trusted source implementations and
writers that preserve that contract; they do not authenticate an actor or authorize a caller of the change API.

## What a decision reflects

A decision reflects the grant sources **at the moment it read them**. Host inputs (subject model, resource,
tenant, before hooks) are prepared once. Sources are read once, then the pipeline evaluates once. A write that
commits while the policy is being evaluated does not make AzGuard retry the check, and hooks, model events and
policies never run twice because of a source read.

The database source reads the panel state and the grant rows in **one read-only transaction** on its pinned
connection:

| Driver | Statement |
|---|---|
| PostgreSQL | `START TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY` |
| MySQL / MariaDB | `SET TRANSACTION ISOLATION LEVEL REPEATABLE READ`, then `START TRANSACTION READ ONLY` |
| SQLite | `BEGIN DEFERRED` |

Rows are turned into grants after `COMMIT`. If anything fails after the snapshot started, it is rolled back.
If the rollback fails too, the connection is dropped, so no transaction stays open. A read inside a tentative
authority transaction (see [Decisions](/concepts/decisions)) or a test baseline uses that transaction and a
bounded check of the state before and after the read instead.

## The state token

`$decision->state` is the **observed state**: storage, panel, incarnation, panel version, epoch and, for a
subject's grants, the subject's revision.

- Grant changes made through AzGuard raise the panel version and the revision of the affected subject.
- A change whose subjects are not known raises the epoch: `touch`, `azguard:state:reset`, dynamic permission
  definitions, or a generic write through a mutation. A reset raises it in the same transaction as the new
  incarnation.
- Revision rows are never deleted. A missing row means revision 0.

The token covers the **grant source state only**. It does not cover host data that policies, scopes or
conditions read (the subject model, the resource, membership tables).

## Cache keys

Cached permission sets are keyed by storage, incarnation, epoch, subject revision, registry fingerprint, cache
generation and query scope. The **panel version is not part of the key**, so a write to another subject does
not evict anybody else's entry. On a cache hit, the decision's state comes from one statement that reads
`panel_state` LEFT JOIN `subject_revisions`, never from the cache entry, so it still shows the current panel
version. Reads inside an authority transaction are never published to the shared cache.

Keys also bind panel, subject, tenant, source, read mode and authority identity. A `Reads::Default` entry
cannot satisfy a `Reads::Primary` lookup, even when both modes resolve to the same physical handle.
The cache holds raw authority; membership, policy, conditions and restrictions are evaluated per operation.
That evaluation uses the supplied host models, so the caller must reload stale host records when required.

Cache key isolation is not byte integrity. Shared entries use a versioned HMAC envelope verified before
the allowed-class payload decoder, with finite TTL and bounded previous-key verification as described in
[SEC-04](./security.md#sec-04-serialized-authority-is-authenticated-before-use).
Even authenticated entries still depend on correct source revisions and can be replayed at an unchanged
key until expiry. Redis access control and source fencing remain necessary.

## Primary freshness and replicas

With `consistency(reads: Reads::Primary)` (the default) and `StateRefresh::Check`, a check that starts after a
revoke has committed never uses the revoked grant. `StateRefresh::Request` reads the observed state once per
request or job. Revokes committed by other processes become visible on the next request.

`Reads::Default` may read from a replica. A replica can lag behind the primary, so **replica mode is not strict
freshness**: a decision may reflect a state from before a committed revoke. `azguard:doctor` warns about it
(`consistency.reads`). A freshness receipt that would make replica reads wait for a known commit is on the
roadmap (`ROADMAP.md` in the repository).

Sensitive writes and exports must load host records **and** authority from primary and use
`StateRefresh::Check`. Configuring primary authority reads alone does not refresh a host model loaded from
a replica, and `StateRefresh::Request` can retain authority observed before a revoke in the same request.

For a sensitive update, delete, role administration, export or download, select primary authority for each
concrete check even when the panel defaults to replica reads:

```php
$record = Order::onWriteConnection()->findOrFail($id);
$allowed = $access->onPrimary()->hasPermission('orders.update', $record);
// Or pass $request->onPrimary() to the decision engine.
```

`onPrimary()` returns a new wrapper or request; it does not alter the panel or refresh a model already held by the
caller. It selects the write PDO for the database source's state and grants and isolates its cache and request memo.
Keep `StateRefresh::Check` for immediate revocation visibility even across repeated primary checks. Custom external
sources provide their own transport and consistency contract; this override cannot force them onto a primary.
Mixed-mode batches whose panel states differ fail closed under the DecisionSet consistency contract.

### Choosing primary or replica reads

1. Does a user act on a grant or revoke they just made, or must a revoke take effect at once? Use
   `Reads::Primary` (the default).
2. Is the decision made in a job or a long-running worker that must see revokes made by other processes? Keep
   `Reads::Primary` and add `StateRefresh::Check`.
3. Is stale authorization for the lag of the replica acceptable, and do you need the read load off the primary?
   `Reads::Default` may read from the replica. Measure the lag first and watch the `consistency.reads` finding of
   `azguard:doctor`.
4. Do you need replica reads and read-your-writes together? AzGuard has no freshness receipt (see
   `ROADMAP.md`); read from the primary for that operation.

## DecisionSet

`decideMany()` starts every request first (admission, before hooks). Participating database assignment reads then
share **one snapshot per physical PDO connection and transaction initializer context (`contextIdentity()`)**. This
covers the observed state of each participating subject, cache lookups, and raw rows for cache misses. Logical stores
sharing both the handle and the initializer context retain their own table prefixes and cache namespaces, including
when different read modes resolve to that same handle. Policies and hooks run outside the snapshot.
`DecisionSet::states()` reports one state token per storage and panel that contributed database state.

The guarantee is weaker in these cases:

- Panels on different physical connections are read in separate snapshots, including a primary and a replica.
- Storages or panels on the same physical PDO with different transaction initializer contexts (`contextIdentity()`)
  are read in sequential snapshots so transaction-local state never bleeds across them; commits can occur between
  those snapshots.
- Requests inside an authority transaction or a test baseline keep their own read.
- With request-level state refresh, subjects whose requests can all use cached assignments under an already
  observed state skip the snapshot.
- Each `decideMany()` call has its own snapshots. When splitting a large batch, chunks may see different states.

Within each snapshot, observed-state reads are grouped by source, read mode and subject type, with up to 500 IDs
per IN list. That is below the bound-parameter limit of every supported driver.

A set may name at most `decision_sets.max_subjects` distinct subjects (default 500; repeated requests for one
subject count once). A larger set throws `DecisionSetTooLargeException` before any hook runs or any row is
read. The package keeps the set together so participating reads can share a snapshot on each physical connection
and transaction initializer context.
A longer snapshot also holds back PostgreSQL vacuum, InnoDB purge and SQLite WAL checkpoints. To decide more
subjects, either raise the limit or split the set yourself and accept the weaker guarantee:

```php
// Separate chunks may observe different states.
foreach (array_chunk($requests, 500) as $chunk) {
    foreach ($access->decideMany($chunk) as $decision) { /* ... */ }
}
```

`array_chunk()` by request is safe when each request names a different subject. Otherwise, chunk by subject.

## Failures

A decision that could not be computed is denied with a failure reason, never with a policy outcome
(`Decision::failure()`):

| Kind | Reasons | Reference HTTP status |
|---|---|---|
| none (outcome) | `not_granted`, `restricted`, … | 403 |
| `Transient` | `source_error`, `consistency_error` | 503 with `Retry-After` |
| `Contract` | `policy_error`, `hook_error`, `restriction_error`, `condition_error`, `context_filter_error` | 500 |

Any failed source read fails the whole decision: there are no partial grants, and a failed read never grants
super admin. In a `DecisionSet`, each decision keeps its own outcome. `failures()` lists the ones that failed,
and `failure()` returns the most severe kind. `visibleTo()` throws `VisibilityNotSupportedException` with
`source_error` or `consistency_error`; it never returns an empty list instead.

`AzGuard::authorize()` throws an `AuthorizationException` that Laravel normally renders as 403. Laravel Gate
preserves a policy's denial status, such as 404, and defaults to 403. The `azguard.can` middleware uses 403 by
default and honors the status of a matching `#[CheckPermission]`.

Use `DecisionResponder::authorize($access->decide($permission, $model))` to opt into the mapping above. It throws
`AuthorizationException` (403) for an ordinary denial and `DecisionFailedException` (503 or 500) for a failure.
The failure response has a generic message, with the reason available on the exception for logging.

The host can report failures through Laravel's exception handler.

```php
// bootstrap/app.php
->withExceptions(function (Exceptions $exceptions): void {
    $exceptions->report(function (DecisionFailedException $e): void {
        Log::warning('authorization failed', ['reason' => $e->reason->value, 'kind' => $e->failure->value]);
    });
})
```

## Failure semantics

What a failure at each point of a change or a decision leaves behind. A change is one storage transaction.

| Point | Outcome | Retry | Surfaced as |
|---|---|---|---|
| Database error before or after the panel-state update | the whole change rolls back: no rows, no version bump, no event, no journal row | safe; a deadlock or lock timeout is retried by the root itself | the database exception |
| A pipe cancels or breaks the continuation | the whole operation, composite siblings included, rolls back | safe | `ChangeCancelledException` or the contract exception |
| A participant (for example the audit journal) fails | the whole change rolls back, rows the participant already wrote included | safe | the participant's exception |
| A listener of `StorageTouched` fails after the commit | the state stays committed; nothing rolls back | do not repeat the change: it is applied | the listener's exception |
| A source, policy, hook, restriction or condition throws during a decision | the decision is denied with a failure reason, never allowed | by kind: `Transient` may be retried, `Contract` is a defect | `Decision::failure()` (see [Failures](#failures)) |
| A malformed runtime permission or key | refused before any write | fix the input | `InvalidPermissionKeyException` |
| A grant expires (`expires_at <= now`) | denies from that instant, also from a warm cache | n/a | `not_granted` |
| Replica lag | a strict read goes to the primary; a lagging read is bounded by the state token check | n/a | see [Primary freshness and replicas](#primary-freshness-and-replicas) |

Not asserted by a test, and therefore not a guarantee: the behaviour of a persistent cache store that is unreachable
during a decision. The store belongs to the host; monitor it and set `cache.ttl` so that a stale entry is bounded.

## visibleTo and time of check

`visibleTo()` builds a query from the grants it read. The rows are loaded later, when the query runs. A grant
revoked between building the query and loading the rows can still show a row once. Query construction is
not a reservation of authority for a later write, bulk action or export.
The same applies to an already-created cursor and to eager-loaded relations: neither re-reads authority for
each row. Build a new visibility query after an authority change; pagination totals and ordering describe the
authority captured by that query, not a live stream of later revocations.

Exact visibility allows at most 1,000 distinct selected contexts and 1,000 contribution witnesses across
sources, including repeated witnesses for one context. Exceeding either bound raises
`VisibilityNotSupportedException` (`selection_budget`) before changing the host Builder. It does not filter a
page after pagination. Sources materialize their selections before this check and must themselves bound their
own work. Database expression-depth and parameter limits can be lower than these logical bounds on a given engine.

For sensitive use, reload each concrete record from primary and check it again with `check()` or
`authorize()` using primary authority and `StateRefresh::Check`. Revalidate its panel, tenant and assignment
scope and current host membership/policy inputs. Do not trust a previously selected id or captured Builder
as authorization for the record used now.

This narrows the race; it does not make check and use atomic. A revoke can still commit after the fresh
check and before the host effect. If that is unacceptable, the host write/export and every competing
revoke must share an explicit transaction/lock/fence protocol. Keep the relevant locks through the effect
and use compatible ordering on both paths. Separate database connections or an ordinary transaction
wrapper alone do not coordinate those operations. State tokens cover grant authority, not arbitrary host
rows or a future external export; the host must define the atomic boundary it can actually enforce.

## Writing outside AzGuard

The guarantees hold only for writes made through AzGuard: the public change API (`grantRole()`, `grants()`,
`permissions()` and the other managers) and a change participant ([hooks and plugins](/advanced/hooks-and-plugins)) that writes its own tables
in the same transaction. Editing `azg_*` tables by hand or restoring a backup bypasses revisions and epochs. Afterwards,
run `azguard:state:reset {panel}`, which starts a new incarnation and raises the epoch.

These APIs are trusted backend primitives, not a universal authorization gate for their caller. At an
HTTP/Livewire boundary, the host must authenticate the actor server-side and explicitly authorize actor,
target, role, tenant and assignment scope before calling them. `actingAs()` and explicit actor arguments
provide audit attribution, not proof of identity or permission to grant. Jobs and CLI need an explicit
trusted host policy too; there is no universal HTTP user in those contexts.

## Lock ordering

Every write of a panel first locks its `panel_state` row (`SELECT … FOR UPDATE`). It then writes grants, and
raises the version, epoch and subject revisions at the root commit. Subject revisions are written in a fixed
order. A mutation of several panels locks them in sorted panel order. Host transactions that also lock
`azg_panel_state` must use the same order, or they risk deadlocks. Reads take no locks.

## SQLite

SQLite without WAL is supported. In rollback-journal mode, a read transaction and a write exclude each other, so
checks can wait on writes or fail with `SQLITE_BUSY`. `azguard:doctor` warns about this (`storage.sqlite`).
AzGuard never turns on WAL itself. Configure `journal_mode = wal` and a `busy_timeout` on the connection when
the database is used concurrently. See [Operations](/advanced/operations#sqlite).

## Custom sources: the FencesReads contract

A source that implements `FencesReads` returns a `StateToken` from `state($panel, $tenant)`:

- The token changes whenever the source's grants change, and it does not change otherwise.
- It is cheap to read and has no side effects.
- It is safe to call before and after a read of the source's grants.

AzGuard reads the state before and after each read of the source, up to three times. If the state keeps
changing, the decision fails with `consistency_error`. Only the source read is repeated; nothing else runs
again. Because these tokens are opaque and carry no subject revision, the source's cached sets are keyed by its
whole state.

The source must coordinate its writer and token update so equal tokens cannot enclose changed authority.
A false or unchanged token defeats fencing; neither Redis isolation nor HMAC can detect that lie. Fencing
stabilizes the source read attempt only and does not lock later host operations. See
[SEC-05](./security.md#sec-05-a-read-reports-the-authority-it-actually-consumed).
