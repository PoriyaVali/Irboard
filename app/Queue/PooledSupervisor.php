<?php

namespace App\Queue;

use Laravel\Horizon\Supervisor;

/**
 * A Horizon supervisor whose queues can share workers.
 *
 * With balance "auto" Horizon keeps at least one worker for every queue, and a
 * worker is a PHP process with 30 MB of its own that waits most of the time.
 * Queues joined by "+" in config/horizon.php get their workers together: a
 * worker takes the jobs of the first queue first, and all of them grow and
 * shrink as one (PooledAutoScaler). Later versions of Horizon can do much the
 * same, but none of those runs on Laravel 8.
 */
class PooledSupervisor extends Supervisor
{
    protected function createProcessPoolPerQueue()
    {
        return collect(explode(',', $this->options->queue))->map(function ($queues) {
            return $this->createProcessPool($this->options->withQueue(str_replace('+', ',', $queues)));
        });
    }
}
