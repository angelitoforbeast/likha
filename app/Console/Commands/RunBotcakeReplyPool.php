<?php

namespace App\Console\Commands;

use App\Services\Chatbot\BotcakeReplyPool;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;

/**
 * The bot replies pool (BotcakeReplyPool; supervisor: deploy/supervisor/*-botcake-reply.conf). Tumatakbo nang
 * --max-time segundo, saka lumalabas nang malinis (hinihintay ang mga nasa himpapawid) at binubuhay ulit ng supervisor.
 * Tumatanggi kapag may ibang buhay na pool sa parehong bahagi, o buhay na pool na iba ang bilang ng proseso.
 * Spec 384: kapag ang bilang (services.botcake.reply_pools, BOTCAKE_REPLY_POOLS) ay N > 1, N na proseso (--shard=0..N-1,
 * hal. numprocs=N at --shard=%(process_num)s sa supervisor), bawat isa sa sariling bahagi ng mga page (ang tuntunin ng
 * sequence pool). N = 1: iisang proseso, gaya ng dati.
 */
class RunBotcakeReplyPool extends Command
{
    protected $signature = 'botcake:reply-pool {--max-time=3600 : Seconds before a clean exit (supervisor starts it again)} {--shard=0 : This process\'s share of the pages (0 to the number of reply pools - 1)}';
    protected $description = 'Send the chatbot replies to Botcake in their own pool, apart from chatblast, at the per-page rate';

    private bool $stop = false;

    public function handle(): int
    {
        $shard = (int) $this->option('shard');
        $pool = new BotcakeReplyPool(null, null, $shard);
        if ($shard < 0 || $shard >= $pool->pools) {
            $this->error('botcake:reply-pool --shard=' . $shard . ' is outside the number of reply pools, ' . $pool->pools
                . ' (services.botcake.reply_pools, BOTCAKE_REPLY_POOLS; shares 0 to ' . ($pool->pools - 1) . ').');
            Sleep::for(10)->seconds(); // para hindi paulit-ulit na binubuhay ng supervisor (Sleep: faked in tests)
            return self::FAILURE;
        }
        if (!$pool->start()) {
            $this->error('Another botcake:reply-pool is running' . ($pool->pools > 1 ? ' for share ' . $shard : '') . ', or with another number of reply pools.');
            Sleep::for(10)->seconds(); // para hindi paulit-ulit na binubuhay ng supervisor (Sleep: faked in tests)
            return self::FAILURE;
        }
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT, SIGQUIT] as $sig) pcntl_signal($sig, fn () => $this->stop = true);
        }

        $this->info('botcake:reply-pool started' . ($pool->pools > 1 ? ' (share ' . $shard . ' of ' . $pool->pools . ')' : '')
            . ', up to ' . $pool->replyMax() . ' bot replies at a time.');
        $pool->run(max(10, (int) $this->option('max-time')), fn () => $this->stop);
        $this->info('botcake:reply-pool stopped.');

        return self::SUCCESS;
    }
}
