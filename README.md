# Laravel MCP Undo

[![Tests](https://img.shields.io/github/actions/workflow/status/metalinked/laravel-mcp-undo/tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/metalinked/laravel-mcp-undo/actions/workflows/tests.yml)
[![GitHub Release](https://img.shields.io/github/v/release/metalinked/laravel-mcp-undo?style=flat-square)](https://github.com/metalinked/laravel-mcp-undo/releases)
[![Total Downloads](https://img.shields.io/packagist/dt/metalinked/laravel-mcp-undo?style=flat-square)](https://packagist.org/packages/metalinked/laravel-mcp-undo)
[![License](https://img.shields.io/packagist/l/metalinked/laravel-mcp-undo?style=flat-square)](https://github.com/metalinked/laravel-mcp-undo/blob/main/LICENSE.md)

Undo what an AI agent changed in your Laravel app.

When an agent writes to your database through [laravel/mcp](https://github.com/laravel/mcp), this package keeps the values from before and after. The agent, or you, can then put them back. If somebody edited those records in the meantime, the undo is refused, so newer work is never overwritten.

![Animation: an agent puts three offers on a home page and the second one is undone. Then it lowers a price, a colleague edits it, and the undo is refused.](https://raw.githubusercontent.com/metalinked/laravel-mcp-undo/main/art/demo.gif)

It undoes database changes only. Files, calls to other services and emails already sent are not undone. If your models delete files when a record changes, read [Files](#files) first: an undo can delete one that is in use.

This is an early version (0.x). If an undo does something you did not expect, please [open an issue](https://github.com/metalinked/laravel-mcp-undo/issues).

## Requirements

PHP 8.2 or later with the `zlib` extension, Laravel 12.41 or later (13 included) and `laravel/mcp` 1.1 or later. SQLite, MySQL or PostgreSQL.

## Installation

The package is on [Packagist](https://packagist.org/packages/metalinked/laravel-mcp-undo). Install it with Composer and create its table:

```bash
composer require metalinked/laravel-mcp-undo
php artisan migrate
```

Run `php artisan migrate` after updating the package too.

Add the `Undoable` trait to your MCP server:

```php
use Metalinked\McpUndo\Mcp\Concerns\Undoable;

class AppServer extends Server
{
    use Undoable;

    protected array $tools = [
        UpdatePost::class,
    ];
}
```

Your tools stay as they are. The server now records what they write and has two more tools, `mcp_undo_list_changes` and `mcp_undo_revert_change`. The prefix keeps them apart from your own. After a write, the agent is told the change number.

If your server already has its own tools to list or undo changes, remove them from `$tools`, and from its instructions if they are named there. With both, the agent may pick either one, and an undo made with yours is not marked as undone in this log. Add the table of your old log to `ignore_tables` too.

## What the agent gets

After a write, a text that follows the answer of the tool: "Recorded as change #42. Use mcp_undo_revert_change to undo it." If the tool answers with structured content, the same text is there too, as `mcp_undo`, because some clients give the agent nothing else:

```json
{"post": {"id": 1}, "mcp_undo": "Recorded as change #42. Use mcp_undo_revert_change to undo it."}
```

If the tool has an `outputSchema()`, the client receives it with that key added, as an optional one. If your tests compare the whole structured content of a tool that writes, add the key there.

`mcp_undo_list_changes` gives the latest changes with the values before and after. Values of more than 200 characters are shortened to the part that changed, with their real length in `shortened`, and so are those in the answer of an undo. A list that is too long leaves out the rows of the oldest changes, and says how many in `more_changes`. To read the values of one change whole, the agent passes its `id`. The log always keeps them whole, and that is what an undo restores.

## What gets recorded

What a tool call writes to the database through Laravel. One tool call is one change.

- Eloquent models, with or without events: `save()`, `saveQuietly()`, `withoutEvents()`, soft deletes and restores.
- Mass writes: `Post::where(...)->update(...)`, `$post->comments()->delete()`, `insert()`, `upsert()`, `increment()`, `truncate()`.
- The query builder (`DB::table(...)`) and simple SQL (`DB::update('update ...')`).
- Many-to-many relations, also on pivot tables without a primary key.
- What the database does on its own through foreign keys: `cascadeOnDelete()` and `nullOnDelete()`.
- What your observers and listeners write.

Tables that Laravel and common packages write on their own are skipped: sessions, cache, jobs, tokens and activity or audit logs. If your app keeps its own log of activity, add its table to `ignore_tables` in the config, or an undo will take its rows back too. If one of the skipped names, such as `revisions`, is a table with content of yours, add it to `record_tables`.

A few statements cannot be recorded. The agent is told, with the table when it is known, a warning is logged, and the whole call cannot be undone, so nothing is left half undone:

- one statement that writes more than 1,000 rows, or a call that writes more than 10,000 (`max_rows` and `max_rows_per_call` in the config)
- `insertUsing()`, and SQL written by hand with joins, `on duplicate key` or `with`
- changing the primary key of a row
- tables with invisible columns on MySQL, or with blobs as keys on SQLite
- changes to the schema

## Checking that it works

The package relies on how Laravel and `laravel/mcp` work inside. To check that it records and undoes with the versions you have installed, now and after updating them:

```bash
php artisan mcp-undo:check
```

It runs a tool call of its own, not one of your server, and its undo against a database in memory. Yours is only used for the log entry, which is rolled back. It needs the `pdo_sqlite` extension. The command fails if something is wrong, so you can also run it in your CI or when you deploy.

## Recording by hand

To give a change your own summary, or to log several changes in one tool call, use the `RecordsChanges` trait in a tool:

```php
use Metalinked\McpUndo\Mcp\Concerns\RecordsChanges;

class UpdatePost extends Tool
{
    use RecordsChanges;

    public function handle(Request $request): Response
    {
        // Validate and authorize as usual, then:
        $post = Post::findOrFail($request->get('id'));

        $this->recordChanges($request, function ($changes) use ($post, $request) {
            $changes->update($post, ['title' => $request->get('title')]);
            $changes->sync($post, 'tags', $request->get('tag_ids'));
        }, summary: "Post: {$post->title}");

        return Response::text('Saved.');
    }
}
```

Everything the callback writes is recorded, with these methods or without them. It runs in a database transaction together with the log entry. If nothing changes, nothing is logged. Without `Undoable` on the server, add `ListChanges::class` and `RevertChange::class` to its tools yourself.

| Method | What it does |
| --- | --- |
| `create(Post::class, $attributes)` | Fills and saves a new model, and returns it |
| `update($post, $attributes)` | Fills and saves |
| `save($post)` | Saves a model you have already modified |
| `delete($post)` | Deletes, or soft deletes. `force: true` force deletes |
| `restore($post)` | Restores a soft deleted model |
| `sync($post, 'tags', $ids)` | `sync()` on a many-to-many relation |
| `pivot($post, 'tags', fn ($tags) => $tags->attach($id))` | Anything else on the relation |

## From your code and the terminal

Outside MCP (a job, an AI feature that calls Eloquent directly), use the facade:

```php
use Metalinked\McpUndo\Facades\McpUndo;

$change = McpUndo::record('nightly-cleanup', fn ($changes) => $changes->delete($comment));

McpUndo::revert($change);
```

From the terminal:

```bash
php artisan mcp-undo:list
php artisan mcp-undo:revert 42
```

## What an undo does

| The change | The undo |
| --- | --- |
| Updated columns | Puts the previous values back, only in those columns |
| Soft deleted a record | Restores it |
| Deleted a record | Inserts it again with the same key |
| Changed a many-to-many relation | Restores the pivot rows, extra pivot columns included |
| Created a record | Deletes it, unless something else uses it (see below) |

An undo is refused when:

- a column the change wrote has a different value now
- a row of a relation was edited, or one it removed was added again. Rows that others added are kept
- a record it touched is gone, or a record it deleted exists again. A database notification that its user has read or deleted does not count
- it was already undone, or it is an undo itself
- some of its writes could not be recorded
- the database rejects the old values, for example because a unique value has been taken
- a record it created is used by others now
- your application says so (see below)

When the later edits are changes in this log, the refusal says which ones to undo first and in what order: "Undo changes #11 and #9 first, in that order, if the user wants to lose them too." It only names them when the user can see them all and undoing them is enough. If somebody also edited the same values outside MCP, it does not.

Each undo is logged as a change too, with the user who asked for it.

Your model events run during an undo, to keep caches and search indexes up to date. What your observers and listeners write to the database at that moment is taken back, so they need no check of their own. The exception is what they write to skipped tables, such as an activity log: it stays. Emails and notifications [are stopped](#emails-and-notifications). Files and calls to other services are up to you.

## Files

Many apps delete the old file in an `updated` event when a record gets a new one. That event runs during the undo too. The record points again at the old file, which is gone, and the event deletes the new one. Both are lost.

Refuse those undos in a service provider:

```php
McpUndo::blockRevertUsing(function (Change $change) {
    $lost = $change->affectedModels()->contains(
        fn ($record) => $record instanceof Document && $change->before($record, 'path')
    );

    return $lost ? 'the file it had before has been deleted.' : null;
});
```

`$change->before($record, 'path')` is the path that the record had before the change. It is null if the change did not write that column or created the record, and then the undo goes ahead.

An undo can also fail after the event has run. The database goes back, but a deleted file does not. Delete files only once the transaction is committed:

```php
static::updated(function (Document $document) {
    $old = $document->getOriginal('path');

    if ($old && $document->wasChanged('path')) {
        DB::afterCommit(fn () => Storage::delete($old));
    }
});
```

## Creations

Undoing a creation deletes the record. That is refused when other records point at it, such as the comments somebody added to a new post, so their work is not lost. The package looks at the database's foreign keys and at the model's `hasOne`, `hasMany`, `morphMany` and `belongsToMany` relations (with a declared return type). Records created by the same change are undone first and do not count.

Two kinds of reference cannot be detected: a polymorphic one with neither a foreign key nor a relation on the model, and ids kept inside a JSON or text column, such as `item_ids: [3, 7]`. If a model is used that way, refuse the undo yourself (see below).

To delete records of some models even when they are used:

```php
// config/mcp-undo.php
'delete_even_if_used' => [App\Models\Draft::class], // or '*'
```

What the database deletes in cascade, or your model in its events, goes with the record. The undo lists it, but it cannot be undone.

## Refusing an undo

Some things cannot be taken back, such as a newsletter that has already gone out. Implement `BlocksRevert` on the model:

```php
use Metalinked\McpUndo\Contracts\BlocksRevert;
use Metalinked\McpUndo\Models\Change;

class Newsletter extends Model implements BlocksRevert
{
    public function revertBlockedReason(Change $change): ?string
    {
        return $this->sent_at ? 'it has already been sent.' : null;
    }
}
```

The model is asked however its row was written, also with the query builder or by a foreign key. For that, the package looks for the model of the table in `app/Models` and in the morph map. Models kept anywhere else are only asked about what was written through them.

When the rule is about more than one model, write it once in a service provider:

```php
use Metalinked\McpUndo\Facades\McpUndo;
use Metalinked\McpUndo\Models\Change;

McpUndo::blockRevertUsing(function (Change $change) {
    $pages = $change->affectedModels()->map(fn ($record) => match (true) {
        $record instanceof Page => $record,
        $record instanceof Section => $record->page,
        default => null,
    });

    return $pages->contains('status', 'published') ? 'the page is already published.' : null;
});
```

`$change->affectedModels()` has the models that the change wrote, as they are now, or as they were if they have been deleted. A record whose tags changed is there too. Rows of a table without a model are not. `$change->wrote($record, 'status')` tells whether the change wrote that column, and `$change->before($record, 'status')` what it had before, as the database holds it, without casts.

You can call `blockRevertUsing()` more than once, for example from several modules. The first one that gives a reason refuses the undo.

## After an undo

`afterReverting()` runs your code when an undo is done, for example to add a line to your own history. It gets the undo and the change that was undone.

You need it if your records go through a review. Say the agent edits an approved post, which takes it back to draft, and then somebody changes its price. Undoing the agent's edit makes the post approved again, with a price that nobody approved. The undo is not refused, because nobody edited the same columns. To leave it as a draft:

```php
McpUndo::afterReverting(function (Change $undo, Change $original) {
    foreach ($undo->affectedModels() as $record) {
        if ($record instanceof Post && $undo->wrote($record, 'status')) {
            $record->update(['status' => 'draft']);
        }
    }
});
```

What it writes to the database becomes part of the undo, so the agent is told how the records ended up. It runs inside the transaction of the undo. If it fails, nothing is undone, and it can throw `CannotRevert` to refuse. After a deadlock it runs again, so leave calls to other services for `DB::afterCommit()`. If you call `afterReverting()` more than once, everything runs, in the same order.

## Servers that can be read only

If your server has a mode without writing, take the undo away from the agent too:

```php
class AppServer extends Server
{
    use Undoable;

    protected function offersUndo(): bool
    {
        return (bool) config('mcp.write');
    }
}
```

The agent does not get the two tools. Whatever the other tools write is still recorded, and you can undo it from the terminal or from your code.

## Emails and notifications

Emails and notifications that your model events send through Laravel during an undo are stopped, also when they go through a queue. To send them anyway, set `send_messages` to `true` in the config.

The package cannot stop a listener that calls another service directly. Check it there:

```php
if (! McpUndo::isReverting()) {
    Http::post('https://example.com/webhook', [...]);
}
```

It is also true in the queued jobs that come out of an undo.

## Who can see and undo

By default each user sees and undoes only their own changes. To let admins see everything, add this to a service provider:

```php
McpUndo::authorizeUsing(
    fn (?User $user, Change $change) => $user?->is_admin || $change->isBy($user)
);
```

Changes made without a user, as on a local stdio server, are visible to requests without a user.

The agent's undo also asks your policies. If the user was allowed to update a post when the tool changed it and is not any more, the undo is refused. The same goes for `create`, `delete`, `forceDelete` and `restore`, and for what your models' global scopes hide, such as the records of another tenant. What the tool wrote beyond the user's own permissions is not asked, because an undo would then be refused for no reason.

This works for models with a policy or a global scope. For the rest, and for the old values that `mcp_undo_list_changes` shows, `authorizeUsing()` decides. In a multi-tenant app where it lets users see the changes of others, make sure it checks the tenant.

`McpUndo::revert()` called from your own code asks nothing. Pass `authorize: true` and the user to check as above.

To record which AI client made each change, for example with Laravel Passport:

```php
McpUndo::resolveClientUsing(fn (?User $user) => $user?->token()?->client?->name);
```

## Sensitive data

The log holds whatever your records hold, including password hashes if a tool writes them. The values are compressed and encrypted with your application key. The summary, the tool and the ids of the user and the record are not.

If you change `APP_KEY`, keep the old one in `APP_PREVIOUS_KEYS`, or the changes logged before cannot be undone. To store plain JSON, set `encrypt` to `false`.

`mcp_undo_list_changes` hides each model's `$hidden` columns and those in the `redact` config from the agent. It does so too when the row was written without the model, if the model is in `app/Models` or in the morph map. Anywhere else, add the column to `redact`.

## How long changes are kept

30 days. Set `MCP_UNDO_KEEP_DAYS` in your `.env`, or `keep_days` in the config, to keep them longer or shorter. `null` keeps them forever.

Old changes are deleted once a day by Laravel's scheduler. Each new change also deletes up to 100 of them, so the table does not keep growing where the scheduler does not run. To clean it yourself:

```bash
php artisan mcp-undo:prune
php artisan mcp-undo:prune --days=7
```

A short edit takes about 0.8 KB on MySQL, so 10,000 of them take about 8 MB. Editing long texts takes about as much as the texts.

## Reliability

- If something fails while recording, your tool still writes the same as without the package. The agent is told that the change was not recorded.
- A deadlock is passed on to your application, so `DB::transaction(..., attempts: 3)` tries again as usual.
- An undo is a single transaction: everything goes back or nothing does.
- The tests compare the whole database before the tool and after the undo, for more than 70 ways of writing, on the three databases. A second suite mixes them at random, makes the package fail on purpose and runs several processes at once.
- Recording reads the rows before and after each write. On a local MySQL, a tool call with one update takes between 1.5 and 7 ms more, depending on the setup.

## Configuration

```bash
php artisan vendor:publish --tag=mcp-undo-config
```

It sets the table name, how long changes are kept, whether they are encrypted, how many rows can be recorded, the models that can be deleted even when used, whether an undo can send emails, the tables to ignore or to record, the columns to ignore (such as view counters) and the columns to hide from the agent.

## Limitations

- Jobs that write later and what a database trigger writes are not undone.
- A write made straight on the PDO object (`DB::getPdo()`) is not seen: it is not recorded and there is no warning.
- `created_at` and `updated_at` are not compared, and an updated row keeps its latest `updated_at`.
- Undoing the creation of a model with soft deletes leaves it in the trash.
- Tested on SQLite, MySQL 8.0 and PostgreSQL 17. MariaDB and SQL Server have not been tested.
- `McpUndo::record()` only covers the connection of the log with its transaction. If the callback fails, what it wrote to another connection stays. An undo covers all the connections it writes to.
- On MySQL, a `FLOAT` column comes back with 6 digits. `DOUBLE` and `DECIMAL` keep them all.

## Reporting a problem

If a write was not recorded, or an undo did not leave the database as it was, open an [issue](https://github.com/metalinked/laravel-mcp-undo/issues). [CONTRIBUTING.md](CONTRIBUTING.md) says what to include. For security problems, follow [SECURITY.md](SECURITY.md) instead.

## License

Made by [Metalinked](https://metalinked.net/en), a web development studio in Barcelona. MIT license, see [LICENSE.md](LICENSE.md).
