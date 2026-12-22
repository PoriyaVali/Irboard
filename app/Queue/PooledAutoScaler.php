<?php

namespace App\Queue;

use Illuminate\Support\Collection;
use Laravel\Horizon\AutoScaler;
use Laravel\Horizon\Supervisor;

/** Counts the jobs of every queue a pool serves; Horizon's own knows one queue per pool. */
class PooledAutoScaler extends AutoScaler
{
    protected function timeToClearPerQueue(Supervisor $supervisor, Collection $pools)
    {
        $connection = $this->queue->connection($supervisor->options->connection);
        return $pools->map(function ($pool, $queues) use ($connection) {
            $total = ['size' => 0, 'time' => 0];
            foreach (explode(',', $queues) as $queue) {
                $size = $connection->readyNow($queue);
                $total['size'] += $size;
                // Not every queue has run a job since the last snapshot. One
                // that counted as nothing would never get another worker as
                // long as a different one has work.
                $total['time'] += $size * max(1, $this->metrics->runtimeForQueue($queue));
            }
            return $total;
        });
    }
}
