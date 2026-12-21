<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Queue;

use Carbon\Carbon;
use Illuminate\Database\ConnectionInterface;

/**
 * Queue stats for the database driver, read from the queue_jobs and
 * queue_failed_jobs tables. A job is "reserved" (in-flight) once a worker has
 * picked it up (reserved_at is set); otherwise it is pending.
 */
class DatabaseQueueStatsProvider implements QueueStatsProvider
{
    public function __construct(
        protected ConnectionInterface $db
    ) {
    }

    public function totals(): array
    {
        $pending = (int) $this->db->table('queue_jobs')->whereNull('reserved_at')->count();
        $reserved = (int) $this->db->table('queue_jobs')->whereNotNull('reserved_at')->count();
        $failed = (int) $this->db->table('queue_failed_jobs')->count();

        return compact('pending', 'reserved', 'failed');
    }

    public function queues(): array
    {
        $rows = $this->db->table('queue_jobs')
            ->selectRaw('queue, sum(case when reserved_at is null then 1 else 0 end) as pending, sum(case when reserved_at is not null then 1 else 0 end) as reserved')
            ->groupBy('queue')
            ->get();

        $queues = [];

        foreach ($rows as $row) {
            $queues[$row->queue] = [
                'pending' => (int) $row->pending,
                'reserved' => (int) $row->reserved,
            ];
        }

        return $queues;
    }

    /**
     * The first job, by id, that has been due for at least $minAge seconds
     * without a worker picking it up. Asking for jobs already that late, rather
     * than the earliest due one, means a delayed job that has only just become
     * due can't hide an older backlog, and the lookup can stop at the first
     * match.
     *
     * @param string[] $exceptQueues
     * @return array{age: int, queue: string}|null
     */
    public function waitingSince(int $minAge, array $exceptQueues = []): ?array
    {
        $now = Carbon::now()->getTimestamp();

        $job = $this->db->table('queue_jobs')
            ->select('queue', 'available_at')
            ->whereNull('reserved_at')
            ->where('available_at', '<=', $now - $minAge)
            ->when($exceptQueues, fn ($query) => $query->whereNotIn('queue', $exceptQueues))
            ->orderBy('id')
            ->first();

        return $job ? ['age' => $now - (int) $job->available_at, 'queue' => (string) $job->queue] : null;
    }
}
