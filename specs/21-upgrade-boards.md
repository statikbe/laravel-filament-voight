# Upgrade Boards

**Date:** 2026-12-30
**Status:** implemented
**Builds on:** `05-search.md` (package filters), `19-sortable-version-keys.md`
(version ranges in SQL)

Filter on a package and its installed version, and make a kanban board of the
projects that show. Add members, and move each project from *To do* to
*Done*. Each card says whether the project is still affected.

---

## Why

A vulnerability in one package often touches many projects. Voight shows which
ones, but not who works on what or what is left. A board keeps that list and
the progress in one place.

## Goals

- **Create:** make a board directly from a filtered table.
- **Track:** one card per project, in *To do*, *In progress* or *Done*.
- **Check:** a badge shows *Still affected* or *Fixed*, from current data.
- **Share:** every panel user sees every board. The owner picks the members who
  can move its cards.
- **Archive:** an archived board is read-only and keeps its cards.

## Non-goals

- Assignees, due dates and custom columns.
- Editing, deleting or mentioning in comments.
- Notifications.
- Sharing with a team.
- Adding projects to an existing board.

## Anti-goals

- Cards that move on their own on a board made from a package filter. Boards made
  from a vulnerability do move cards: see `22-board-automation.md`.
- An admin override. Only the owner and the members can move cards.
- A public link.

---

## Approaches considered

- **A. A board follows its filter**, so new matches appear as cards.
  - Cons: the list changes while people work on it, and fixed projects
    disappear from the board.
- **B. A board keeps the projects it was made with, and re-checks the filter**
  for the badge only.
  - Pros: a stable list, with live status.

**Chosen: B.**

## Data model

`voight_boards`:

| Column | Type | Notes |
|---|---|---|
| `id` | ulid | |
| `name` | string | |
| `created_by` | FK users | The owner. Deleting the user deletes the board |
| `criteria` | json, nullable | The package filter; null = no badge |
| `archived_at` | timestamp, nullable | |

`voight_board_project`, the cards:

| Column | Type | Notes |
|---|---|---|
| `board_id` | FK, cascade | Primary key with `project_id` |
| `project_id` | FK, cascade | |
| `column` | string | `Enums\BoardColumn`: `to_do`, `in_progress`, `done` |
| `position` | unsigned int | Order in the column. Gaps are allowed |

`voight_board_user`, the members: `board_id`, `user_id`, both cascade, primary
key on the pair. The owner is not a member.

## Criteria

`Support\BoardCriteria` reads the filter from the table's query builder. The
result has the settings shape of `ProjectPackageOperator`: package ids,
severities, and a minimum and maximum version with their operators.

- **From installations:** the package of the page, plus the installed version
  rule. Without a version rule, every installed version counts as affected.
- **From projects:** the installed package rule.
- Other filters narrow the cards, but are not part of the criteria.
- The criteria are null when the filter does not map to one rule: no package
  rule, "not installed", an "or" group, several rules, or a value that is not a
  version. The board then works without badges and versions.

A project is **Still affected** when at least one environment matches the
criteria. `ProjectPackageOperator` runs the check, so the badge and the
projects filter always agree. With severities, the latest scan decides, so the
badge changes after the next scan.

## Creating a board

`CreateBoardAction` asks for a name and members, then opens the new board.

- **Package page, Installations tab:** a header action. It takes every filtered
  installation on all pages, one card per project. It is disabled when the
  table is empty.
- **Projects table:** a bulk action on the selected projects.

Cards start in *To do*, ordered by project name.

## Panel

**Boards** in the Settings navigation group (after Tag types) lists all boards, in the
tabs *Active* and *Archived*.

```
Upgrade acme                    [Rename & members] [Archive] [Delete]
acme/library < 2.0.0

To do (2)              In progress (1)        Done (1)
┌───────────────────┐  ┌───────────────────┐  ┌───────────────────┐
│ Webshop         ≡ │  │ Intranet        ≡ │  │ Portal          ≡ │
│ Customer · Team   │  │ Customer · Team   │  │ Customer · Team   │
│ Still affected    │  │ Still affected    │  │ Fixed             │
│ production 1.4.0  │  │ production 1.2.0  │  │ production 2.0.0  │
└───────────────────┘  └───────────────────┘  └───────────────────┘
```

- Drag a card by its handle. It uses the sortable script Filament ships.
- Each card also has "Move to" buttons, for the keyboard and touch screens.
- The project name is a link when the user can view the project.

## Access

| | Owner | Member | Others |
|---|---|---|---|
| View (list and board, archived too) | yes | yes | yes |
| Move cards | yes | yes | no |
| Rename, share, archive, restore, delete | yes | no | no |

- "Others" means every other panel user. Their board is read-only.
- Every move checks `Board::canMoveCards()`. A removed member is stopped at once.
- The checks are on the model, not in a policy. A host's super admin can bypass
  policies, and boards have no admin override.
- Every panel user sees the name, customer, team and installed versions of every card,
  also for a project they cannot open.
- A move is refused for an archived board, an unknown column, or a project that
  is not on the board. The board row is locked during a move.

## Comments

A card has a comment button with the count. It opens a slide-over with the thread and a textarea.

- `voight_board_card_comments`: `board_id`, `project_id`, `user_id` (null after the user is deleted), `body`, `created_at`.
- Plain text, escaped, line breaks kept, required, at most 2000 characters.
- Everyone who views the board reads. The owner and the members write, as for moves. An archived board is read-only.
- The page refuses a project that is not a card of the board.
- No edit, delete, mentions or notifications.

## Testing

- Comments: write and read access, escaping, validation, foreign project.

- Both create actions: distinct projects, all pages, criteria, null criteria.
- Moves: another column at the same index, reorder, insert, refused moves.
- Access: read-only outsider, removed member, owner-only actions.
- Archive and restore, delete, list tabs.
- Badge per environment, version and severity; no badge without criteria.
- The number of queries does not grow with the number of cards.

## Change log

| Date | Change |
|---|---|
| 2026-12-30 | First version |
| 2026-12-30 | Every panel user can view every board; moving cards stays with owner and members. Requested by the user |
| 2026-12-31 | Cards on vulnerability boards move after a scan, cards show their history and the project's tags. Before, no card moved on its own; now a deployed fix must show without manual work. Approved by the user. See `22-board-automation.md` |
| 2026-12-31 | Plain text comments on cards, for extra information. Requested by the user |
