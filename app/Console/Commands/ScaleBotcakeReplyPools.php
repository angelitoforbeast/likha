<?php

namespace App\Console\Commands;

use App\Services\Chatbot\ReplyPoolScale;
use App\Services\Chatbot\ReplyPoolScaler;
use Illuminate\Console\Command;

/**
 * Spec 387: the number of reply pools, by itself (ReplyPoolScaler). On the schedule every minute while
 * BOTCAKE_REPLY_POOLS_AUTO is on. --dry-run prints the numbers and the decision and writes nothing; --status prints one
 * line (the number, floor, ceiling, generation, last change and why, the shards' beats). It never starts or stops a process.
 */
class ScaleBotcakeReplyPools extends Command
{
    protected $signature = 'botcake:reply-pool-scale {--dry-run : Print the numbers and the decision; write nothing} {--status : Print the current number and the shards in one line}';
    protected $description = 'Scale the number of bot reply pools between BOTCAKE_REPLY_POOLS and BOTCAKE_REPLY_POOLS_MAX by how long replies wait';

    public function handle(ReplyPoolScaler $scaler): int
    {
        if ($this->option('status')) {
            $this->line(ReplyPoolScaler::status());
            return self::SUCCESS;
        }
        if (!ReplyPoolScale::auto()) {
            $this->line('reply pools: the auto scale is off (BOTCAKE_REPLY_POOLS_AUTO); nothing to do.');
            return self::SUCCESS;
        }
        $dry = (bool) $this->option('dry-run');
        $r = $scaler->run($dry);
        $s = $r['signals'];
        $c = $r['current'];
        $d = $r['decision'];
        $this->line('signals (last ' . ReplyPoolScaler::settings()['window_seconds'] . ' s, ' . $s['replies'] . ' replies): ' . ReplyPoolScaler::numbers($s) . ($s['ok'] ? '' : ' (a read hit its time limit)'));
        $this->line('now ' . $c['pools'] . ' (floor ' . ReplyPoolScale::floor() . ', ceiling ' . ReplyPoolScale::ceiling() . ', generation ' . $c['gen'] . ')');
        $this->line('decision: ' . ($d['pools'] !== null && $d['pools'] !== $c['pools'] ? $c['pools'] . ' -> ' . $d['pools'] . ' (' . $d['reason'] . ')' : 'no change (' . $d['reason'] . ')')
            . ($dry ? ' [dry run: nothing written]' : ''));

        return self::SUCCESS;
    }
}
