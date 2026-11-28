<?php

namespace App\Console\Commands;

use App\Services\Chatbot\ProblemsPanel;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Spec 317, kada minuto: ang banner ng mga problema (ProblemsPanel) at ang Bot Health ng echo (ChatEchoes) ay dito
 * kinukuwenta at iniimbak, hindi sa web request: ang isang mabagal na query ay naghintay ng ilang minuto ang page (504).
 * Isang takbo lang sa isang pagkakataon (lock, bukod sa withoutOverlapping ng schedule, para pati ang manu-manong takbo);
 * sa MySQL, ang bawat SELECT ay may hangganang ChatbotResultsWarm::STATEMENT_SECONDS. Isang linya ng log kada takbo, may
 * segundo ng bawat bahagi; warning kapag may pumalyang bahagi (ang huling mabuti nito ay nananatili sa banner).
 */
class ChatbotProblemsWarm extends Command
{
    public const LOCK = 'chatbot:problems-warm';
    /** Kapareho ng withoutOverlapping(15): ang lock ng namatay na proseso ay hindi haharang nang matagal. */
    private const LOCK_SECONDS = 900;

    protected $signature = 'chatbot:problems-warm';

    protected $description = 'Build and store the problems banner and the echo Bot Health (never on a page request)';

    public function handle(ProblemsPanel $panel): int
    {
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        if (!$lock->get()) {
            Log::info('chatbot:problems-warm skipped: the previous run is still going');

            return self::SUCCESS;
        }
        $t = microtime(true);
        $guard = ChatbotResultsWarm::guard();
        try {
            $r = $panel->warm();
        } catch (Throwable $e) {
            $r = ['failed' => ['run' => mb_substr($e->getMessage(), 0, 200)], 'secs' => []];
        } finally {
            if ($guard !== null) ChatbotResultsWarm::unguard($guard);
            $lock->release();
        }
        $secs = implode(', ', array_map(fn ($k, $v) => sprintf('%s %.1f s', $k, $v), array_keys($r['secs']), $r['secs']));
        $line = sprintf('chatbot:problems-warm %s in %.1f s%s', $r['failed'] ? 'failed ' . implode(', ', array_keys($r['failed'])) : 'stored',
            microtime(true) - $t, $secs !== '' ? ' (' . $secs . ')' : '');
        $r['failed'] ? Log::warning($line, ['errors' => $r['failed']]) : Log::info($line);
        $this->line($line);

        return $r['failed'] ? self::FAILURE : self::SUCCESS;
    }
}
