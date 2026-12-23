# Contributing

Bug reports are the most useful contribution, above all a write that was not recorded or an undo that did not leave the database as it was. Include the code of the write, the database and the output of `php artisan mcp-undo:check`.

## Working on the code

```bash
composer install
composer test
composer test-hard
composer format
composer analyse
```

- A new way of writing goes first into `writes()` in `tests/RoundTripTest.php`. It compares the whole database before the tool and after the undo.
- A write that cannot be recorded has to be reported to the agent. Doing nothing in silence is a bug.
- Recording can never change what the tool of the application does.
- The tests use SQLite in memory and also run on MySQL and PostgreSQL in GitHub Actions. To run them there on your machine, set `DB_CONNECTION` and the other `DB_*` variables to a database whose name ends in `_test`: the tests drop its tables.
- `composer test-hard` mixes writes at random, makes the package fail on purpose and runs several processes at once. It takes about a minute.
- If the behaviour changes, update the README and the changelog in the same pull request.
