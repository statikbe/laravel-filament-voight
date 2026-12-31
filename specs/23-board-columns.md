# Board Columns

**Date:** 2026-12-31
**Status:** implemented
**Builds on:** `21-upgrade-boards.md`, `22-board-automation.md`

A board owner adds own columns to an upgrade board, for steps such as review.

---

## Goals

- **Manage:** the owner adds, renames, orders and removes columns, per board.
- **Use:** the owner and the members move cards into these columns.
- **Keep:** the card history stays readable after a column is removed.

## Non-goals

- A change to the fixed columns *To do*, *In progress* and *Done*.
- Columns that several boards share.
- Own columns before *In progress*.

---

## Data

`voight_boards.custom_columns`, nullable JSON. A list of `{id, name, removed}`
in display order. `id` is a ULID that the server makes.

A card stores a `BoardColumn` value or the id of a custom column in
`voight_board_project.column`. The card history does the same.

A removed column stays in the list with `removed: true`. The history reads its
name from that entry. A renamed column also shows its new name in the history.

## Rules

- The display order is *To do*, *In progress*, custom columns, *Done*.
- Only the owner manages columns. No admin override. Not on an archived board.
- A name is required, has 50 characters or less, and is unique among the custom
  columns of the board.
- Cards in a removed column go to the end of *In progress*. The card history
  shows the move, with the owner as actor.
- A move into a column that no longer exists is refused with a notification.
- Automation treats a custom column as *In progress*. A card stays in it when the
  result is *In progress*. It moves to *Done* or *To do* when spec 22 says so.
- The progress count uses *Done* only.

## UI

A *Columns* header action on the board page, with a repeater. The owner adds,
renames, reorders and removes there. The board wraps its columns to a new row
when the screen is too narrow.

## Change log

| Date | Change |
|---|---|
| 2026-12-31 | First version. Design approved by the user |
