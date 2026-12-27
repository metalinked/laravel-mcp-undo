# Changelog

## 0.5.0 - 2026-12-27

Run `php artisan migrate` after updating. The table of changes has a new column, and without it nothing is recorded. `php artisan mcp-undo:check` says if it is missing.

- Fixed: in apps with more than one table of users, somebody could see and undo the changes of a user with the same id in another table. Changes now keep the table of the user. For the ones logged before, only the id is compared, until they are deleted.
- `$change->isBy($user)` tells whether a user made the change. Use it in `authorizeUsing()` instead of comparing `user_id`.
- Rows that swapped a unique value, such as a new order with a unique `position`, can be undone. Before, the undo was refused.
- Fixed: with `delete_even_if_used`, an undo was refused when a foreign key deletes in cascade, and left orphans when the model deletes its children in an event. What hangs from the record goes with it now, and the undo lists it.
- A database notification that its user has read or deleted no longer blocks the undo.
- Fixed: when an undo writes to several database connections and is refused, it no longer leaves part of it done.
- Fixed: a number in a `double` column came back with 14 digits.
- `$change->wrote()` and `$change->before()` read the change once. With the example of the README for files, an undo of 1,000 rows took almost 9 seconds and now takes 0.3.
- The answers of `mcp_undo_list_changes` and `mcp_undo_revert_change` have a maximum length of about 40 KB. `more_changes` says how many rows were left out.
- With the tool search of `laravel/mcp`, a change has the names of the tools that wrote it, not `execute_tools`.
- Tested with PHP 8.5.

## 0.4.1 - 2026-12-27

- Fixed: an undo could say that it was done and leave the old value out. It happened with mass updates and `saveQuietly()`, when a cast of the model makes both values equal, such as 5 and 3 with a `boolean` cast.
- Fixed: undoing an insert could also delete an older row. It needed a key made by the database and a unique index on part of the table (`where deleted_at is null`), on PostgreSQL or SQLite. Those indexes, and the ones on an expression, are no longer taken as what identifies a row.
- Fixed: with `Relation::enforceMorphMap()`, the writes to models that are not in the map were not recorded, and `McpUndo::record()` failed.
- Fixed: `mcp_undo_list_changes` showed the `$hidden` columns of a model when the row had been written without it, for example with `DB::table()`.
- Fixed: when `McpUndo::record()` could not record something, the agent was not told and no warning was logged.
- Fixed: the agent was given the number of a change that the tool had rolled back.
- Fixed: a deadlock while deleting old changes was hidden from the transaction of the application. Old changes are no longer deleted inside one.
- Fixed on PostgreSQL: an `insert` of several rows was reported as not recorded when the database writes a value in another way, such as 10 in a decimal column.
- Fixed on PostgreSQL: a creation could not be undone if the model has a `latestOfMany()` relation.
- Inserts whose key is made by the database, such as a UUID by default, are recorded without needing a unique index.

## 0.4.0 - 2026-12-24

- Fixed: when a tool answers with structured content, some clients did not give the agent the change number, nor the warning that something was not recorded. Both are now in the structured content too, as `mcp_undo`. Tools with an `outputSchema()` declare the key to the client. Tests that compare the whole structured content of a tool that writes need it added.
- `mcp_undo_list_changes` and the answer of `mcp_undo_revert_change` shorten the values of more than 200 characters to the part that changed, and say so in `shortened`. What is stored does not change.
- When an undo is refused because of later edits that are in the log too, the message says which changes to undo first and in what order, instead of "Change it by hand". For a creation, it says that the undo would delete the record with those edits.
- `mcp_undo_list_changes` accepts the `id` of a change, to read its values whole.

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
