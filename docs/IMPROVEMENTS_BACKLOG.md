# Improvements backlog

Findings of the core hardening review (2026-12-31) that were not fixed there: outside the core, low impact, or in
need of a design decision. Each was found by reading the code; none has a failing test yet unless noted.

## High

None open. The `subjectResolver()` findings of the Filament package were fixed on this branch.

## Needs a design decision

None open.

## Low

| Where | Issue | Suggested fix |
|---|---|---|
| `DEVELOPMENT.md` | The PHP and Packman versions in the text are older than the Composer floor and the Packman commit CI pins. | Update the instructions. |
| `packages/core/src/Sources/Relation/RelationSource.php`, `roleGrants()` | Every scope is resolved with its own query and the source has no batch capability, so a decision set over many scopes is N+1. | Add the batch read capability. |
| `packages/core/src/Directories/Internal/ModelSubjectDirectory.php`, `packages/scopes/src/Internal/QueryScopeDirectory.php` | Membership is asked once per scanned candidate, up to 10 000 in one search. A membership that queries makes the search N+1. | Offer an optional batch membership contract. |
| `packages/scopes/src/Internal/ScopeEligibility.php`, `adapterAllowsMany()` | A decision set calls `allowsMany()` of the access adapter once per check with a single scope, so the batch method of the adapter saves nothing. | Group the checks that share subject, role and grant. |
| `packages/audit/src/Internal/JournalPruner.php`, `batch()` | The ids are ordered by primary key while the filter uses the `al_time` index, so the planner may walk the primary key and the last, empty batch may read the whole journal. | Order by `occurred_at, id`. Check the plan on each engine first. |
