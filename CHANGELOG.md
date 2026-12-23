# Changelog

## Unreleased

- `offersUndo()` on the server hides the two tools from the agent, for servers that can be read only.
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
