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
