<?php

namespace Metalinked\McpUndo;

use Closure;
use Illuminate\Contracts\Queue\Job;

/**
 * Knows whether the code that runs is part of an undo. The model events of an undo reach the
 * application's listeners, and nobody should get an email because of it. The queued jobs that
 * come out of an undo carry a mark, since they run later and in another process.
 */
final class Reverting
{
    private const MARK = 'mcpUndo';

    private int $running = 0;

    /** @var array<int, true> Marked jobs that are running */
    private array $jobs = [];

    /**
     * @template T
     *
     * @param  Closure(): T  $undo
     * @return T
     */
    public function run(Closure $undo): mixed
    {
        $this->running++;

        try {
            return $undo();
        } finally {
            $this->running--;
        }
    }

    public function isActive(): bool
    {
        return $this->running > 0 || $this->jobs !== [];
    }

    /**
     * What to add to the payload of a job that is being queued now.
     *
     * @return array<string, true>
     */
    public function payload(): array
    {
        return $this->isActive() ? [self::MARK => true] : [];
    }

    public function jobStarted(Job $job): void
    {
        if ($job->payload()[self::MARK] ?? false) {
            $this->jobs[spl_object_id($job)] = true;
        }
    }

    public function jobEnded(Job $job): void
    {
        unset($this->jobs[spl_object_id($job)]);
    }

    /**
     * The answer for Laravel's "sending" events, where false stops the message.
     */
    public function allowMessage(): ?false
    {
        return $this->isActive() && ! config('mcp-undo.send_messages') ? false : null;
    }
}
