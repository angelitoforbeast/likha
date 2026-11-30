<?php

namespace App\Services\OwnerPrivate;

use App\Jobs\RunChatbotFlow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 334: whether the database or the chatbot is busy, for owner-private:fill. Two light looks that change nothing:
 * - how many queries the database is running now: its own counter (MySQL's Threads_running status), which reads no
 *   table and needs no extra permission. A slow or busy database has more of them at once;
 * - how many jobs of the chatbot queues are due and not started. The workers normally take them at once, so waiting
 *   jobs mean that the chatbot is behind. Jobs that wait for a later time don't count.
 * A look that fails counts as busy: the fill can always go on the next night.
 */
class QuietCheck
{
    /** Why it isn't quiet, or null when it is. */
    public function busy(): ?string
    {
        try {
            $n = $this->runningQueries();
        } catch (\Throwable) {
            return 'the number of running queries could not be read';
        }
        if ($n > (int) config('owner_private.fill_max_queries', 6)) return "the database is busy: $n queries";

        $n = 0;
        try {
            $queue = Queue::connection((string) config('queue.chatbot_connection'));
            foreach ([RunChatbotFlow::HIGH_QUEUE, RunChatbotFlow::QUEUE] as $name) $n += (int) $queue->pendingSize($name);
        } catch (\Throwable) {
            return 'the chatbot queues could not be read';
        }

        return $n > (int) config('owner_private.fill_max_jobs', 5) ? "the chatbot is busy: $n jobs are waiting" : null;
    }

    /** The queries that the database is running now, this one included (SQLite has no other ones). */
    protected function runningQueries(): int
    {
        return match (DB::getDriverName()) {
            'mysql', 'mariadb' => (int) (DB::selectOne("SHOW GLOBAL STATUS LIKE 'Threads_running'")?->Value ?? throw new \RuntimeException('no Threads_running')),
            'pgsql'            => (int) DB::selectOne("SELECT COUNT(*) AS n FROM pg_stat_activity WHERE state = 'active'")->n,
            default            => 1,
        };
    }
}
