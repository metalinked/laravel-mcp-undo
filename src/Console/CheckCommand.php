<?php

namespace Metalinked\McpUndo\Console;

use Composer\InstalledVersions;
use Illuminate\Console\Command;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Metalinked\McpUndo\Capture;
use Metalinked\McpUndo\Check\CheckRecord;
use Metalinked\McpUndo\Check\CheckServer;
use Metalinked\McpUndo\Check\CheckTransport;
use Metalinked\McpUndo\McpUndo;
use Metalinked\McpUndo\Models\Change;
use RuntimeException;
use Throwable;

/**
 * The package relies on how Laravel and laravel/mcp work inside. If an update changes that,
 * better to find out here than when somebody needs an undo.
 */
class CheckCommand extends Command
{
    protected $signature = 'mcp-undo:check';

    protected $description = 'Check that changes are recorded and undone with the installed versions';

    public function handle(): int
    {
        $this->components->twoColumnDetail('PHP', PHP_VERSION);
        $this->components->twoColumnDetail('Laravel', $this->laravel->version());
        $this->components->twoColumnDetail('laravel/mcp', InstalledVersions::getPrettyVersion('laravel/mcp') ?? '?');

        $log = $this->check('The table of changes is up to date', fn () => (new Change)->getConnection()->getSchemaBuilder()->hasColumn((new Change)->getTable(), 'user_type')
            ?: throw new RuntimeException('Run php artisan migrate.'));

        if (! extension_loaded('pdo_sqlite')) {
            $this->components->warn('The rest needs the pdo_sqlite extension, to write to a database in memory instead of yours.');

            return $log ? self::SUCCESS : self::FAILURE;
        }

        return $log && $this->check('A tool call is recorded and undone', $this->roundTrip(...)) ? self::SUCCESS : self::FAILURE;
    }

    /**
     * A whole tool call and its undo. Its records are in memory, and what it logs in the
     * application's database is rolled back.
     */
    private function roundTrip(): void
    {
        config(['database.connections.'.CheckRecord::CONNECTION => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $records = DB::connection(CheckRecord::CONNECTION);
        $log = (new Change)->getConnection();
        $log->beginTransaction();

        // Without what the application added to it: its callbacks do not expect these records
        $configured = app(McpUndo::class);
        $this->useInstance(new McpUndo);

        try {
            $records->getSchemaBuilder()->create('records', function (Blueprint $table) {
                $table->id();
                $table->string('name');
            });
            app(Capture::class)->suspend(fn () => $records->table('records')->insert(array_fill(0, 5, ['name' => 'old'])));
            $picture = fn () => $records->table('records')->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all();
            $before = $picture();

            $server = new CheckServer($transport = new CheckTransport);
            $server->start();
            $answer = $transport->call('check');
            $change = Change::query()->latest('id')->first();

            if ($answer['error'] || $change?->tool !== 'check' || $change->unrecorded || $picture() === $before) {
                throw new RuntimeException("The writes of the tool were not all recorded. It answered: {$answer['text']}");
            }

            $answer = $transport->call('mcp_undo_revert_change', ['id' => $change->id]);

            if ($answer['error'] || $picture() !== $before) {
                throw new RuntimeException("The undo did not put everything back. It answered: {$answer['text']}");
            }
        } finally {
            $this->useInstance($configured);
            $log->rollBack();
            DB::purge(CheckRecord::CONNECTION);
        }
    }

    private function useInstance(McpUndo $instance): void
    {
        $this->laravel->instance(McpUndo::class, $instance);
        Facade::clearResolvedInstance(McpUndo::class);
    }

    private function check(string $what, callable $check): bool
    {
        try {
            $check();
        } catch (Throwable $e) {
            $this->components->twoColumnDetail($what, '<fg=red;options=bold>FAILED</>');
            $this->components->error($e->getMessage());

            return false;
        }

        $this->components->twoColumnDetail($what, '<fg=green;options=bold>OK</>');

        return true;
    }
}
