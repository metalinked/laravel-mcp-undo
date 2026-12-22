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
- The tests also run on MySQL and PostgreSQL in GitHub Actions. The README says how to run them there on your machine.
- If the behaviour changes, update the README and the changelog in the same pull request.
