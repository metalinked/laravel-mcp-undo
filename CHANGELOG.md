# Changelog

## 0.3.0 - 2026-12-24

- `$change->before($record, 'path')` gives the value that a column had before the change.
- `blockRevertUsing()` and `afterReverting()` can be called more than once. Before, the last call replaced the others without any warning.
- The tables that the package skips are no longer in the config. `ignore_tables` is only for yours, and a config published before works as it is. If you had taken a table out of that list to have it recorded, add it to the new `record_tables`.
- The README warns about models that delete files in their events, since an undo can delete a file in use, and shows how to avoid it.

## 0.2.1 - 2026-12-23

- Fixed: on a server with its own `__construct()`, nothing was recorded and the two tools did not show up, without any error.
- The README is more exact about the requirements, what is recorded and when an undo is refused.

## 0.2.0 - 2026-12-23

- `McpUndo::blockRevertUsing()` refuses undos from one place, with the whole change at hand.
- `McpUndo::afterReverting()` runs your code when an undo is done. What it writes becomes part of the undo. The README explains why apps with a review status need it.
- `$change->affectedModels()` and `$change->wrote()` tell what a change wrote.
- `offersUndo()` on the server hides the two tools from the agent, for servers that can be read only.
- Fixed: `BlocksRevert` was not asked about rows written with the query builder, with SQL or by a foreign key. Some undos that went ahead before are refused now.
- Fixed: the agent was told to use `mcp_undo_revert_change` on servers that do not have it.
- Fixed: `mcp-undo:check` failed in apps whose `authorizeUsing()` does not allow requests without a user.

## 0.1.0 - 2026-12-22

First version.

- Records what the tools of a `laravel/mcp` server write to the database: models, mass writes, the query builder, simple SQL, many-to-many relations and foreign key cascades.
- Adds the tools `mcp_undo_list_changes` and `mcp_undo_revert_change`, and the commands `mcp-undo:list`, `mcp-undo:revert`, `mcp-undo:prune` and `mcp-undo:check`.
- Refuses an undo that would overwrite later edits, that the user has no permission for, or that would leave something half undone.
- Encrypts the log and deletes old changes.
- Stops emails and notifications during an undo.
- Works with PHP 8.2 to 8.4, Laravel 12 and 13, SQLite, MySQL and PostgreSQL.
