# Board Automation

**Date:** 2026-12-31
**Status:** implemented
**Builds on:** `21-upgrade-boards.md`

A card on a vulnerability board moves when a scan shows that the vulnerability
is fixed, or that it came back. Each card shows who or what moved it.

---

## Goals

- **History:** know per environment when a vulnerability was first seen, last
  seen and fixed.
- **Move:** a deployed fix moves the card without manual work.
- **Trace:** a card shows its last moves, by a user or by an audit run.
- **Context:** a card shows the existing tags of its project.

## Non-goals

- Automatic moves on boards made from a package filter.
- Tags that exist only on a card.
- A history of the scans from before this feature. It starts at the next scan.

---

## Vulnerability history

`voight_environment_vulnerabilities`, one row per environment and vulnerability:

| Column | Type | Notes |
|---|---|---|
| `environment_id`, `vulnerability_id` | FK, cascade | Unique pair |
| `first_seen_at` | timestamp | Start of the first scan that reported it |
| `last_seen_at` | timestamp | Start of the last scan that reported it |
| `fixed_at` | timestamp, nullable | Null = open |

`Services\EnvironmentVulnerabilityTracker` updates the rows in the transaction
that records an audit run, for lock file scans and nightly sweeps. The rows do
not depend on audit runs, so `voight:reprocess-lockfiles --fresh` keeps them.

A finding opens the row. A missing finding sets `fixed_at` only when all of
these are true:

- The audit run is completed.
- The latest sync of the environment is completed, has packages and has no
  warnings. It was processed before the scan started.
- That sync was uploaded after `last_seen_at`. A fix needs a new lock file.
- The reported version is no longer installed. A withdrawn advisory is not a
  fix.
- The scanner did not skip the package.

The transactions that record a run are tried up to three times, because two
recordings can deadlock in MySQL. `VulnerabilityDiscovered` fires after the
commit, so a retry does not fire it twice.

## Automatic moves

`MoveBoardCardsJob` runs after the commit, and only when a row opened or was
fixed. A manual move thus stays until the next such change. The job reads the
current rows, so a second run changes nothing.

| Change | Result | Column |
|---|---|---|
| Fixed | A production environment exists, and none is open or unknown | *Done* |
| Fixed | All other cases | *In progress* |
| Opened in production, card in *Done* | Another environment is still fixed | *In progress* |
| Opened in production, card in *Done* | No environment is fixed | *To do* |
| Opened, all other cases | | No move |

- `EnvironmentStage` decides which environments are production.
- A scanned environment that never had the vulnerability does not count as open.
- A production environment without a history row is unknown, and blocks *Done*,
  unless all of these are true:
  - Its latest sync is completed, has packages and has no warnings.
  - A completed run started after that sync was processed.
  - The latest completed run has no finding for the vulnerability. This covers
    a finding from before the history was kept.
  - No package of the vulnerability has an installed version that the scanner
    cannot check: a branch (`dev-*`, `*-dev`) or a version with `:`. Runs do not
    store which packages the scanner skipped.
- A project without a production environment never moves to *Done*.
- A card that a person put in *Done* too early goes back to *In progress* when a
  part is fixed.
- Archived boards do not change. The card goes to the end of the new column.

## Card history

`voight_board_card_moves` has one row per change of column: `board_id`,
`project_id`, `from_column`, `to_column`, `is_automatic`, `user_id`,
`audit_run_id` and `created_at`. A new order in the same column is not recorded.
`is_automatic` is stored, because a deleted user or audit run leaves null ids.

The card shows its last five moves in a closed *History* section. An automatic
move links to its audit run.

## Known limits

- A fix that is deployed before the first scan with this feature does not move a
  card. The environment has no history row to mark as fixed.
- A first clean scan of an unknown production environment does not move the card.
  The next change of the vulnerability does.
- A failed upload that is tried again keeps its upload date. If a scan reported
  the vulnerability between the two, the row stays open until the next upload.
- An upload that leaves out a lock file removes its packages. This can read as
  fixed.
- The badge follows the current findings, and the column follows the history.
  They can differ, for example after a withdrawn advisory.

## Change log

| Date | Change |
|---|---|
| 2026-12-31 | First version. Approved by the user |
| 2026-12-31 | An unknown production environment blocks *Done*: it could move a card too early |
| 2026-12-31 | Review: an unknown environment needs a conclusive last scan, and a deadlock is tried again |
| 2026-12-31 | The migration does not fill the history: boards are not released yet. A finding in the latest completed run blocks *Done* instead. Requested by the user |
