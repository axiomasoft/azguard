# Improvements backlog

Findings of the core hardening review (2026-12-31) that were not fixed there: outside the core, low impact, or in
need of a design decision. Each was found by reading the code; none has a failing test yet unless noted.

## High

| Where | Issue | Suggested fix |
|---|---|---|
| `packages/filament/src/Internal/Authorization/FilamentContext.php:298`, `packages/filament/src/Internal/Exports/ChecksPrepareCsvExport.php:66`, `packages/filament/src/Exports/AuthorizedExportCsv.php:89` | The subject is built from the raw model and ignores `PanelBuilder::subjectResolver()`. `FilamentGateAuthorizer` uses it for decisions and list filtering, so a panel that maps users to other subjects is checked against the wrong identity. `PanelAdmission` had the same defect; its fix and test are the pattern. | Resolve through `ModelSubjectResolver::resolveSubject()`. First decide how the Filament package may reach it, because the class is internal to the core. |
| `packages/filament/src` `GrantEditor.php:443`, `TargetSelector.php:209` | The acting user is built from the raw morph class and key and ignores `subjectResolver()`. `ActingActor` had the same defect in the core and is fixed there. | As above. |

## Needs a design decision

| Where | Issue | Options |
|---|---|---|
| `packages/core/src/Authorization/Internal/Pipeline/Stages/AuthorityStage.php`, `walk()` | In a non-global scope the evaluator and grant conditions run for every contribution, also for those that do not cover the permission. An evaluator that queries makes this N+1. | Match the permission first. This changes behaviour: an evaluator error on an unrelated grant denies today and would then be skipped. Traces change too. |
| `packages/core/src/Authorization/Internal/ContributionQualifier.php`, `qualify()` | A former, unknown or non-grantable role key logs a notice on every decision and keeps the compiled index out of the memo. One stale row makes every check of that subject slower and noisy. | Log once per request and role key, and allow the memo. Existing tests pin one notice per read. |
| `packages/core/src/Authorization/Internal/Cache/SignedEnvelope.php`, `decode()` | `issued > now` rejects an envelope, and `PermissionSetCache::get()` then deletes it. `now` is fixed when the decision starts, so a concurrent request or a host with a slower clock can evict a fresh, valid entry. The result stays correct; only the cache hit is lost. | Allow a small skew, or treat a correctly signed future envelope as a miss without deleting it. |
| `packages/core/src/Authorization/Internal/Query/PredicateCompiler.php`, `comparison()` and `compileIn()` | Values are bound with the PHP type the adapter gave. MySQL and MariaDB coerce across types (`varchar_column = 0` matches non-numeric text), so an adapter that passes the wrong type can match extra rows. | Reject or cast a value whose type does not fit the column type, which is already read from the schema. Needs a MySQL lane test. |
| `packages/core/src/Changes/PreventPrivilegeEscalation.php` | A change without an actor passes, as console work needs. `ActingActor` also gives no actor for a web user the panel does not accept, so that user skips the check. | Tell "no user" from "a user the panel does not know" and refuse the second. The pipe has no way to see the difference today. |
| `packages/core/src/Changes/Internal/ChangePipeline.php`, `sync()` | An expired stored grant counts as present, so syncing a role the subject had until yesterday changes nothing and the subject stays without it. | Renew the expired row, or document that sync ignores expiry. |

## Low

| Where | Issue | Suggested fix |
|---|---|---|
| `packages/core/src/Authorization/Internal/Cache/PermissionSetCache.php`, `compiledIndex()` | Compiled indexes are evicted first in, first out, while permission sets and states are evicted by last use. | Move the entry to the end on a hit. |
| `packages/core/src/Laravel/Gate/GateBridge.php` | A guest is denied with the code `gate_error`, which also names real failures. The code was kept for compatibility. | Introduce a separate code in a minor release and document it. |
| `DEVELOPMENT.md` | The PHP and Packman versions in the text are older than the Composer floor and the Packman commit CI pins. | Update the instructions. |
| `packages/core/src/Sources/Relation/RelationSource.php`, `roleGrants()` | Every scope is resolved with its own query and the source has no batch capability, so a decision set over many scopes is N+1. | Add the batch read capability. |
| `packages/core/src/Storage/Internal/GrantFields.php` | A model field is validated with `Rule::exists`, which MySQL coerces (`5abc` matches 5) on panels without tenants. | Check the key as `ModelKey` does. |
| `packages/core/src/Storage/Internal/GrantFields.php`, `decisionValues()` | A column value without a cast is returned with the type the driver gives, unlike `stored()`. | Canonicalise it the same way. |
| `packages/core/src/Changes/PreventPrivilegeEscalation.php` | Only direct permission wildcards are refused on a dynamic panel; a role with a wildcard can later cover a dynamic permission the actor did not hold. | Apply the same rule to role patterns. |
