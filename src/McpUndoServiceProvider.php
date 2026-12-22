<?php

namespace Metalinked\McpUndo;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\ConnectionEvent;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Queue;
use Illuminate\Support\ServiceProvider;
use Metalinked\McpUndo\Console\CheckCommand;
use Metalinked\McpUndo\Console\ListChangesCommand;
use Metalinked\McpUndo\Console\PruneChangesCommand;
use Metalinked\McpUndo\Console\RevertChangeCommand;

class McpUndoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/mcp-undo.php', 'mcp-undo');
        $this->app->singleton(McpUndo::class);
        $this->app->singleton(Capture::class);
        $this->app->singleton(Reverting::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        // Once per application: app() finds the instance of the current request
        $this->app['events']->listen(QueryExecuted::class, function (QueryExecuted $query) {
            app(Capture::class)->observe($query->sql, $query->bindings, $query->connection, true);
        });

        foreach ([TransactionBeginning::class => 'began', TransactionCommitting::class => 'read', TransactionRolledBack::class => 'rolledBack'] as $event => $step) {
            $this->app['events']->listen($event, function (ConnectionEvent $event) use ($step) {
                app(Capture::class)->transaction($step, $event->connection);
            });
        }

        $this->app['events']->listen(ConnectionEstablished::class, function (ConnectionEstablished $event) {
            app(Capture::class)->hook($event->connection);
        });

        foreach ([MessageSending::class, NotificationSending::class] as $event) {
            $this->app['events']->listen($event, fn () => app(Reverting::class)->allowMessage());
        }

        Queue::createPayloadUsing(static fn () => app(Reverting::class)->payload());

        $this->app['events']->listen(JobProcessing::class, function (JobProcessing $event) {
            app(Reverting::class)->jobStarted($event->job);
        });

        $this->app['events']->listen([JobProcessed::class, JobExceptionOccurred::class], function (JobProcessed|JobExceptionOccurred $event) {
            app(Reverting::class)->jobEnded($event->job);
        });

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/mcp-undo.php' => config_path('mcp-undo.php')], 'mcp-undo-config');
            $this->commands([CheckCommand::class, ListChangesCommand::class, PruneChangesCommand::class, RevertChangeCommand::class]);

            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                if (config('mcp-undo.keep_days') !== null) {
                    $schedule->command(PruneChangesCommand::class)->daily();
                }
            });
        }
    }
}
