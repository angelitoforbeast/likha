<?php

namespace App\Services\Chatbot;

use App\Jobs\RunMissedReplies;
use App\Models\BotcakeChat;
use App\Support\Company;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Spec 325, /chatbot/speed/missed: the customers an outage left without a reply, answered again from one screen.
 *
 * - Candidates: a customer whose last own message (botcake_chats) in the chosen window, on the chosen pages, has no
 *   delivered reply of its own (chatbot_replies.chat_id). A reply to a later message does not count: doubles are allowed.
 *   Customers with no own message in the window (sequence-only) are never candidates: a RESPONSE needs their message.
 * - Every read is bounded by an index (page + received_at, chat_id, type + created_at, page + psid + key) and the preview
 *   has a time budget, so a 48-hour window on every page cannot slow the site the way the one-off scripts did.
 * - The send is a queued job (RunMissedReplies): up to PER_MINUTE runs a minute, least window time left first. Each run
 *   is the page's Main Flow built like ChatbotRunner builds it (startedBy null), under the customer's run lock, after a
 *   per-customer mark (a chatbot_events row) that makes every customer run at most once per window.
 * - Job state lives in the cache, like RunChatblastSetupCheck's progress: the job, its customer list, the sends still in
 *   the send pool, the current job and the list of past jobs.
 * - Spec 368b: a window takes the current company's pages only; the marks are read from its pages; the job state is the
 *   company's own (key(): today's keys for the server's default company), so each company has its own send and list.
 */
class MissedReplies
{
    public const MAX_HOURS = 48;
    public const WINDOW_HOURS = 24;   // Messenger's standard window from the customer's own message
    public const MARGIN_HOURS = 1;    // sending stops this long before the window closes
    public const PER_MINUTE = 200;    // runs a minute (what the Nov 29 run held without #2022)
    public const TICK_SECONDS = 60;
    public const TICK_BUDGET = 50;    // seconds of runs per tick: under the chatbot worker's 300 s timeout and the next tick
    public const STOP_FIRST = 200;    // the early-failure check looks at the first 200 sends
    public const STOP_SHARE = 0.2;    // more than 20% failed among them stops the job
    public const PREVIEW_SECONDS = 12; // the whole preview (and the list a send starts from), under the 15 s the screen promises
    public const CHUNK = 500;
    public const KEEP_DAYS = 30;
    public const KEEP_JOBS = 20;
    public const RESOLVE_TICKS = 15;  // after the last run, minutes to wait for the send pool's results
    public const STALE_MINUTES = 10;  // a running job without a tick this long is stopped (a lost tick never blocks the screen)
    public const MAX_REASONS = 20;
    public const EVENT = 'missed_reply'; // the per-customer mark, also the line in the Inbox
    public const STOP_ERROR = '/#2022\b|restrict/i';
    public const KEY = 'chatbot:missed-replies:';

    /** The buckets of an unanswered customer, in the order they are checked: the first that applies wins. */
    public const BUCKETS = [
        'ordered' => 'Already ordered',
        'done' => 'Already done',
        'off' => 'Page not running',
        'paused' => 'Bot paused',
        'delivered' => 'Question already delivered',
        'closed' => 'Window closed',
        'within' => 'Still within 24h',
    ];

    public function __construct(private ChatbotPage $page, private FlowEngine $engine, private BotcakeOutbox $outbox, private AdGroups $groups)
    {
    }

    /**
     * The form's window (From, To in Manila, "Y-m-d H:i" or "Y-m-d\TH:i") and pages (Botcake page IDs of the page list).
     * @return array{from: CarbonImmutable, to: CarbonImmutable, pages: array<string, string>}
     * @throws MissedRepliesRefused with the message for the screen
     */
    public static function window(array $input): array
    {
        $at = function (mixed $v, string $label): CarbonImmutable {
            $v = is_string($v) ? trim($v) : '';
            if (!preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?$/', $v)) throw new MissedRepliesRefused($label . ' must be a date and time.');
            try {
                $t = CarbonImmutable::createFromFormat('Y-m-d H:i', substr(str_replace('T', ' ', $v), 0, 16), 'Asia/Manila');
            } catch (Throwable) {
                $t = null;
            }
            if (!$t || $t->format('Y-m-d H:i') !== substr(str_replace('T', ' ', $v), 0, 16)) throw new MissedRepliesRefused($label . ' must be a date and time.');

            return $t->second(0);
        };
        $from = $at($input['from'] ?? null, 'From');
        $to = $at($input['to'] ?? null, 'To');
        if ($from->gte($to)) throw new MissedRepliesRefused('From must be before To.');
        if ($to->getTimestamp() - $from->getTimestamp() > self::MAX_HOURS * 3600) throw new MissedRepliesRefused('The window can be at most ' . self::MAX_HOURS . ' hours.');
        $ids = array_values(array_unique(array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', (array) ($input['pages'] ?? []))));
        if (!$ids) throw new MissedRepliesRefused('Choose at least one page.');
        $map = BotcakeChat::pageMap();
        $pages = [];
        foreach ($ids as $id) {
            if (!ctype_digit($id) || !isset($map[$id]) || Company::ofPage($map[$id]) !== Company::current()) throw new MissedRepliesRefused('Choose pages from the list.');
            $pages[$id] = $map[$id];
        }

        return ['from' => $from, 'to' => $to, 'pages' => $pages];
    }

    /**
     * The counts per page and in total (every bucket, "unanswered" = their sum), the first window that closes (Manila,
     * "Y-m-d H:i") and the customers to send to (least time left first): page, psid, at (their last own message, Unix).
     * @param array{from: CarbonImmutable, to: CarbonImmutable, pages: array<string, string>} $w
     */
    public function preview(array $w): array
    {
        $deadline = microtime(true) + self::PREVIEW_SECONDS;
        $from = $w['from']->format('Y-m-d H:i:s');
        $now = now()->toImmutable();
        $blank = ['unanswered' => 0] + array_fill_keys(array_keys(self::BUCKETS), 0) + ['first_close' => null];

        // 1. The last own message of each customer in the window, a page and an hour at a time (page + received_at index).
        $last = [];
        foreach (array_keys($w['pages']) as $pageId) {
            foreach (self::hours($from, $w['to']->format('Y-m-d H:i:s')) as [$a, $b]) {
                self::check($deadline);
                foreach (self::ownMessages((string) $pageId, $a, $b) as $c) {
                    $k = $pageId . ':' . $c->psid;
                    $t = strtotime((string) $c->received_at);
                    // The same message stored twice (same time): one message, answered when either copy is.
                    if (isset($last[$k]) && $last[$k]['at'] === $t) {
                        $last[$k]['ids'][] = (int) $c->id;
                        continue;
                    }
                    $last[$k] = ['page' => (string) $pageId, 'psid' => (string) $c->psid, 'at' => $t, 'ids' => [(int) $c->id]];
                }
            }
        }

        // 2. Answered: a delivered reply tied to that message (chat_id index). Only the unanswered stay.
        $byChat = [];
        foreach ($last as $k => $m) foreach ($m['ids'] as $id) $byChat[$id] = $k;
        foreach (array_chunk(array_keys($byChat), self::CHUNK) as $chunk) {
            self::check($deadline);
            $answered = DB::table('chatbot_replies')->whereIn('chat_id', $chunk)->where('kind', 'send')->whereIn('status', SendStatus::DELIVERED)->distinct()->pluck('chat_id');
            foreach ($answered as $id) unset($last[$byChat[(int) $id]]);
        }
        unset($byChat);

        // 3. The window runs from the customer's newest own message, so a message after the window (answered or not) counts.
        $later = max($w['to']->getTimestamp(), $now->subHours(self::WINDOW_HOURS)->getTimestamp());
        if ($last && $later < $now->getTimestamp()) {
            foreach (array_keys($w['pages']) as $pageId) {
                foreach (self::hours(date('Y-m-d H:i:s', $later), $now->addMinute()->format('Y-m-d H:i:s')) as [$a, $b]) {
                    self::check($deadline);
                    foreach (self::ownMessages((string) $pageId, $a, $b) as $c) {
                        $k = $pageId . ':' . $c->psid;
                        if (isset($last[$k])) $last[$k]['at'] = max($last[$k]['at'], strtotime((string) $c->received_at));
                    }
                }
            }
        }

        // 4. The skips, each one bounded read: orders and this tool's marks since the window start (type + created_at),
        // the page switch, and the customer's run state (page + psid + key).
        self::check($deadline);
        $ordered = self::eventKeys('order', $from);
        $done = self::eventKeys(self::EVENT, $from);
        $runs = [];
        foreach ($w['pages'] as $pageId => $name) $runs[$pageId] = $this->page->runs($name);
        $state = [];
        $byPage = [];
        foreach ($last as $m) $byPage[$m['page']][] = $m['psid'];
        foreach ($byPage as $pageId => $psids) {
            foreach (array_chunk($psids, self::CHUNK) as $chunk) {
                self::check($deadline);
                foreach (DB::table('chatbot_customer_values')->where('page_id', (int) $pageId)->whereIn('psid', array_map('intval', $chunk))
                    ->whereIn('key', [CustomerFields::BOT_PAUSED, CustomerFields::WAIT, CustomerFields::WAIT_UNSENT])->get(['psid', 'key', 'value']) as $r) {
                    $state[$pageId . ':' . $r->psid][$r->key] = (string) $r->value;
                }
            }
        }

        // 5. One bucket per customer.
        $closeBefore = $now->subHours(self::WINDOW_HOURS - self::MARGIN_HOURS)->getTimestamp();
        $out = ['pages' => [], 'total' => $blank, 'customers' => []];
        foreach ($w['pages'] as $pageId => $name) $out['pages'][$pageId] = ['page_id' => (string) $pageId, 'page' => $name] + $blank;
        foreach ($last as $k => $m) {
            $s = $state[$k] ?? [];
            $wait = (string) ($s[CustomerFields::WAIT] ?? '');
            $bucket = match (true) {
                isset($ordered[$k]) => 'ordered',
                isset($done[$k]) => 'done',
                !$runs[$m['page']] => 'off',
                ($s[CustomerFields::BOT_PAUSED] ?? null) === '1' => 'paused',
                $wait !== '' && ($s[CustomerFields::WAIT_UNSENT] ?? null) !== $wait => 'delivered',
                $m['at'] <= $closeBefore => 'closed',
                default => 'within',
            };
            foreach ([&$out['pages'][$m['page']], &$out['total']] as &$row) {
                $row['unanswered']++;
                $row[$bucket]++;
                if ($bucket === 'within') $row['first_close'] = min($row['first_close'] ?? PHP_INT_MAX, $m['at'] + self::WINDOW_HOURS * 3600);
            }
            unset($row);
            if ($bucket === 'within') $out['customers'][] = ['page' => $m['page'], 'psid' => $m['psid'], 'at' => $m['at']];
        }
        usort($out['customers'], fn ($x, $y) => [$x['at'], $x['page'], $x['psid']] <=> [$y['at'], $y['page'], $y['psid']]);
        $fmt = fn (?int $t) => $t === null ? null : date('Y-m-d H:i', $t);
        foreach ($out['pages'] as &$row) $row['first_close'] = $fmt($row['first_close']);
        unset($row);
        $out['total']['first_close'] = $fmt($out['total']['first_close']);
        uasort($out['pages'], fn ($x, $y) => strnatcasecmp($x['page'], $y['page']));
        $out['pages'] = array_values($out['pages']);

        return $out;
    }

    /**
     * Starts a send for the window: refused while another runs (one job at a time, under a lock, so pressing Send twice
     * or two people at once start one job). The customer list is the preview's, taken now; each customer is checked
     * again at their turn.
     * @throws MissedRepliesRefused
     */
    public function start(array $w, ?\App\Models\User $user): array
    {
        if (!BotcakeOutbox::enabled()) throw new MissedRepliesRefused('Replies are switched off on this site, so nothing can be sent.');
        $lock = Cache::lock(self::key('start'), 30);
        if (!$lock->get()) throw new MissedRepliesRefused('A send is being started right now. Wait a moment and look again.');
        try {
            $cur = self::current();
            if ($cur && $cur['status'] === 'running') {
                throw new MissedRepliesRefused('A send is already running (started by ' . $cur['by'] . ' at ' . substr($cur['started_at'], 0, 16) . '). Wait for it to finish.');
            }
            $p = $this->preview($w);
            if (!$p['customers']) throw new MissedRepliesRefused('No customer is left to send to in this window.');
            $id = now()->format('YmdHis') . '-' . Str::lower(Str::random(6));
            $state = [
                'id' => $id, 'status' => 'running', 'by' => $user?->name ?? 'Unknown', 'by_id' => $user?->id,
                'started_at' => now()->format('Y-m-d H:i:s'), 'finished_at' => null,
                'from' => $w['from']->format('Y-m-d H:i'), 'to' => $w['to']->format('Y-m-d H:i'), 'pages' => $w['pages'],
                'total' => count($p['customers']), 'pos' => 0, 'ran' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'sending' => 0,
                'skipped_reasons' => [], 'failed_reasons' => [], 'first' => ['tried' => 0, 'failed' => 0], 'stop_reason' => null,
                'floor' => (int) DB::table('chatbot_replies')->max('id'), 'resolve_ticks' => 0, 'beat' => now()->getTimestamp(),
            ];
            $ttl = now()->addDays(self::KEEP_DAYS);
            Cache::put(self::key('queue:' . $id), $p['customers'], $ttl);
            Cache::put(self::key('job:' . $id), $state, $ttl);
            Cache::put(self::key('current'), $id, $ttl);
            Cache::put(self::key('jobs'), array_slice(array_merge([$id], self::jobIds()), 0, self::KEEP_JOBS), $ttl);
        } finally {
            $lock->release();
        }
        RunMissedReplies::dispatch($id);

        return $state;
    }

    public static function job(string $id): ?array
    {
        $s = Cache::get(self::key('job:' . $id));

        return is_array($s) ? $s : null;
    }

    /**
     * The newest job (running or finished), or null. A running job whose ticks stopped (no progress for STALE_MINUTES,
     * e.g. the queue worker is down) reads as stopped, so it never blocks the next send.
     */
    public static function current(): ?array
    {
        $id = Cache::get(self::key('current'));
        $s = is_string($id) ? self::job($id) : null;
        if ($s && $s['status'] === 'running' && (int) ($s['beat'] ?? 0) < now()->getTimestamp() - self::STALE_MINUTES * 60) {
            $s['status'] = 'stopped';
            $s['stop_reason'] = 'Stopped: no progress for ' . self::STALE_MINUTES . ' minutes (the queue worker may be down).';
            $s['finished_at'] = now()->format('Y-m-d H:i:s');
            Cache::put(self::key('job:' . $s['id']), $s, now()->addDays(self::KEEP_DAYS));
        }

        return $s;
    }

    /** @return array<int, array> the past jobs, newest first */
    public static function jobs(): array
    {
        return array_values(array_filter(array_map(fn ($id) => self::job($id), self::jobIds())));
    }

    private static function jobIds(): array
    {
        $ids = Cache::get(self::key('jobs'));

        return is_array($ids) ? array_values(array_filter($ids, 'is_string')) : [];
    }

    /**
     * One minute of a job: the send pool's results so far, then up to PER_MINUTE runs (or TICK_BUDGET seconds), then the
     * next tick 60 s after this one started. One tick at a time (a lock), so a second dispatch does nothing.
     */
    public function tick(string $id): void
    {
        $lock = Cache::lock(self::key('tick'), self::TICK_SECONDS * 5);
        if (!$lock->get()) return;
        $began = microtime(true);
        $next = now()->addSeconds(self::TICK_SECONDS);
        $again = false;
        try {
            $s = self::job($id);
            if (!$s || $s['status'] !== 'running') return;
            $queue = (array) Cache::get(self::key('queue:' . $id), []);
            $pending = (array) Cache::get(self::key('pending:' . $id), []);
            $this->resolve($s, $pending);
            if ($s['stop_reason'] === null && !BotcakeOutbox::enabled()) $s['stop_reason'] = 'Stopped: replies were switched off on this site.';
            $runs = 0;
            while ($s['stop_reason'] === null && $s['pos'] < count($queue) && $runs < self::PER_MINUTE && microtime(true) - $began < self::TICK_BUDGET) {
                $c = (array) $queue[$s['pos']];
                $s['pos']++;
                $r = $this->runOne($s, $c);
                if ($r['result'] !== 'skipped') $runs++;
                $this->tally($s, $r, $pending);
                $s['beat'] = now()->getTimestamp();
                Cache::put(self::key('job:' . $id), $s, now()->addDays(self::KEEP_DAYS));
            }
            $s['beat'] = now()->getTimestamp();
            if ($s['stop_reason'] !== null) {
                $s['status'] = 'stopped';
            } elseif ($s['pos'] >= count($queue) && (!$pending || $s['resolve_ticks'] >= self::RESOLVE_TICKS)) {
                $s['status'] = 'done';
            } elseif ($s['pos'] >= count($queue)) {
                $s['resolve_ticks']++;
            }
            if ($s['status'] !== 'running') $s['finished_at'] = now()->format('Y-m-d H:i:s');
            $again = $s['status'] === 'running';
            Cache::put(self::key('pending:' . $id), $pending, now()->addDays(self::KEEP_DAYS));
            Cache::put(self::key('job:' . $id), $s, now()->addDays(self::KEEP_DAYS));
        } finally {
            $lock->release();
        }
        if ($again) RunMissedReplies::dispatch($id)->delay($next);
    }

    /**
     * Stops the running job: the next tick sends nothing more. Under the tick lock (waits for a running tick), so a tick
     * in progress cannot write "running" back over it.
     * @throws MissedRepliesRefused when it is not running
     */
    public function stop(string $id, ?\App\Models\User $user): array
    {
        $lock = Cache::lock(self::key('tick'), self::TICK_SECONDS * 5);
        try {
            $lock->block(self::TICK_BUDGET + 10);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            throw new MissedRepliesRefused('The send is busy. Try again in a moment.');
        }
        try {
            $s = self::job($id);
            if (!$s || $s['status'] !== 'running') throw new MissedRepliesRefused('This send is not running.');
            $s['status'] = 'stopped';
            $s['stop_reason'] = 'Stopped by ' . ($user?->name ?? 'Unknown') . '.';
            $s['finished_at'] = now()->format('Y-m-d H:i:s');
            Cache::put(self::key('job:' . $id), $s, now()->addDays(self::KEEP_DAYS));

            return $s;
        } finally {
            $lock->release();
        }
    }

    /** Marks a job failed when its tick threw (the job's failed()), with the reason, so the screen never shows it running. */
    public static function failed(string $id, Throwable $e): void
    {
        $s = self::job($id);
        if (!$s || $s['status'] !== 'running') return;
        $s['status'] = 'stopped';
        $s['stop_reason'] = 'Stopped: the job failed (' . class_basename($e) . ').';
        $s['finished_at'] = now()->format('Y-m-d H:i:s');
        Cache::put(self::key('job:' . $id), $s, now()->addDays(self::KEEP_DAYS));
    }

    /**
     * One customer: checked again at their turn (ordered, already done, window, pause, a run in progress, a delivered
     * question, the page), then the mark, then the Main Flow. The mark is written before the run, under the customer's
     * lock, so a customer is never run twice by this tool for the same window.
     * @return array{result: string, reason?: string, chat?: int, send?: bool}
     */
    private function runOne(array $s, array $c): array
    {
        $pageId = (string) ($c['page'] ?? '');
        $psid = (string) ($c['psid'] ?? '');
        if (!ctype_digit($pageId) || !ctype_digit($psid)) return ['result' => 'skipped', 'reason' => 'Not a customer'];
        $lock = Cache::lock('chatbot-run:' . $pageId . ':' . $psid, ChatbotRunner::LOCK_SECONDS);
        if (!$lock->get()) return ['result' => 'skipped', 'reason' => 'The bot was answering this customer'];
        try {
            $since = $s['from'] . ':00';
            $event = fn (string $type) => DB::table('chatbot_events')->where('page_id', (int) $pageId)->where('psid', (int) $psid)
                ->where('created_at', '>=', $since)->where('type', $type)->exists();
            if ($event('order')) return ['result' => 'skipped', 'reason' => self::BUCKETS['ordered']];
            if ($event(self::EVENT)) return ['result' => 'skipped', 'reason' => self::BUCKETS['done']];
            // The newest own message: the reply answers it, and Messenger's window runs from it (its original time).
            $chat = BotcakeChat::where('page_id', $pageId)->where('psid', $psid)->orderByDesc('id')->limit(50)->get()
                ->first(fn ($x) => !self::notOwn((array) $x->payload));
            if (!$chat || !$chat->received_at || $chat->received_at->lte(now()->subHours(self::WINDOW_HOURS - self::MARGIN_HOURS))) {
                return ['result' => 'skipped', 'reason' => self::BUCKETS['closed']];
            }
            $name = (string) ($chat->page_name ?? '') !== '' ? (string) $chat->page_name : (string) ($s['pages'][$pageId] ?? '');
            $fields = new CustomerFields((int) $pageId, (int) $psid);
            if ($fields->get(CustomerFields::BOT_PAUSED) === '1') return ['result' => 'skipped', 'reason' => self::BUCKETS['paused']];
            if (ChatbotAiQueue::pending($fields)) return ['result' => 'skipped', 'reason' => 'A run of this customer is waiting for the AI or a send'];
            // A question that reached the customer: the run would be read as their answer. One that never arrived is asked again.
            $wait = (string) $fields->get(CustomerFields::WAIT);
            if ($wait !== '' && $fields->get(CustomerFields::WAIT_UNSENT) !== $wait) return ['result' => 'skipped', 'reason' => self::BUCKETS['delivered']];
            $group = $name !== '' ? $this->groups->forCustomer($pageId, $psid, $name) : null;
            $flow = $name !== '' ? $this->page->flow($name, $group) : null;
            if (!$flow || !is_array($flow->graph)) return ['result' => 'skipped', 'reason' => self::BUCKETS['off']];

            ChatbotEvents::write((int) $pageId, (int) $psid, self::EVENT, ['job' => $s['id'], 'by' => (string) $s['by']], $flow->id);
            // The chat is answered now: a runner job still queued for it (or an older one) does nothing.
            if ((int) $fields->get(CustomerFields::LAST_CHAT) < $chat->id) $fields->set(CustomerFields::LAST_CHAT, (string) $chat->id);
            $run = new FlowRun($flow->id, $flow->graph, $name, $pageId, $this->page->botfields($name, $group), $fields, (int) $chat->id,
                (string) $chat->message, (string) $chat->name, $chat->received_at->timezone('Asia/Manila')->format('Y-m-d H:i'));
            $run->adGroup = $group;
            $run->adGroupUnresolved = $this->groups->unresolved;
            if ($this->groups->lookupNote !== null) $run->event('ad_lookup', null, ['note' => $this->groups->lookupNote]);
            try {
                $this->engine->run($run, $this->outbox);
            } catch (Throwable $e) {
                report($e);

                return ['result' => 'failed', 'reason' => 'The run failed (' . class_basename($e) . ')'];
            } finally {
                ChatbotEvents::store($run, (int) $pageId, (int) $psid);
            }

            return self::outcome($run, (int) $chat->id);
        } finally {
            $lock->release();
        }
    }

    /** Sent (a message delivered), sending (in the send pool or after the AI: read later), or failed with the reason. */
    private static function outcome(FlowRun $run, int $chatId): array
    {
        $sends = collect($run->sends);
        if ($sends->contains(fn ($x) => in_array($x['status'], SendStatus::DELIVERED, true))) return ['result' => 'sent'];
        if ($run->sendPending || $run->aiPending) return ['result' => 'sending', 'chat' => $chatId];
        $failed = $sends->firstWhere('status', 'failed');
        if ($failed) return ['result' => 'failed', 'reason' => (string) $failed['error'], 'send' => true];
        $skipped = $sends->firstWhere('status', 'skipped');
        if ($skipped) return ['result' => 'failed', 'reason' => 'Not sent: ' . $skipped['error']];

        return ['result' => 'failed', 'reason' => 'The flow sent nothing' . ($run->stopped !== null ? ' (' . $run->stopped . ')' : '')];
    }

    /** Adds one result to the job, with the stop rules: the first 200 sends, and any #2022 or "restricted". */
    private function tally(array &$s, array $r, array &$pending): void
    {
        if ($r['result'] === 'skipped') {
            $s['skipped']++;
            self::reason($s['skipped_reasons'], $r['reason']);
            return;
        }
        $s['ran']++;
        $first = $s['first']['tried'] < self::STOP_FIRST;
        if ($r['result'] === 'sending') {
            $s['sending']++;
            if ($first) $s['first']['tried']++;
            $pending[$r['chat']] = ['first' => $first];
            return;
        }
        if (!empty($r['send']) || $r['result'] === 'sent') {
            if ($first) $s['first']['tried']++;
        }
        if ($r['result'] === 'sent') {
            $s['sent']++;
            return;
        }
        $this->failure($s, (string) $r['reason'], $first && !empty($r['send']));
    }

    private function failure(array &$s, string $why, bool $first): void
    {
        $s['failed']++;
        self::reason($s['failed_reasons'], $why);
        if ($first) $s['first']['failed']++;
        if ($s['stop_reason'] !== null) return;
        if (preg_match(self::STOP_ERROR, $why)) {
            $s['stop_reason'] = 'Stopped: Meta refused a send with "' . mb_substr($why, 0, 200) . '". Check the page before sending again.';
        } elseif ($s['first']['failed'] > self::STOP_FIRST * self::STOP_SHARE) {
            $s['stop_reason'] = 'Stopped: ' . $s['first']['failed'] . ' of the first ' . $s['first']['tried'] . ' sends failed (more than '
                . (int) (self::STOP_SHARE * 100) . '% of the first ' . self::STOP_FIRST . ').';
        }
    }

    private static function reason(array &$list, string $why): void
    {
        $why = mb_substr(trim($why) !== '' ? trim($why) : 'No reason given', 0, 150);
        if (!isset($list[$why]) && count($list) >= self::MAX_REASONS) $why = 'Other reasons';
        $list[$why] = ($list[$why] ?? 0) + 1;
    }

    /** The send pool's results of the runs still sending (chat_id index, replies newer than the job's start). */
    private function resolve(array &$s, array &$pending): void
    {
        if (!$pending) return;
        foreach (array_chunk(array_keys($pending), self::CHUNK) as $chunk) {
            $rows = DB::table('chatbot_replies')->where('id', '>', (int) $s['floor'])->whereIn('chat_id', $chunk)->where('kind', 'send')
                ->whereIn('status', [...SendStatus::DELIVERED, 'failed'])->orderBy('id')->get(['chat_id', 'status', 'error']);
            foreach ($rows->groupBy('chat_id') as $chat => $list) {
                $p = $pending[(int) $chat] ?? null;
                if ($p === null) continue;
                unset($pending[(int) $chat]);
                $s['sending']--;
                if ($list->contains(fn ($x) => in_array($x->status, SendStatus::DELIVERED, true))) {
                    $s['sent']++;
                    continue;
                }
                $this->failure($s, (string) $list->first()->error, !empty($p['first']));
            }
        }
    }

    /** The customers' own messages of a page in [$a, $b): not the ignored attachment, the Botcake copy or an ad open. */
    private static function ownMessages(string $pageId, string $a, string $b): \Generator
    {
        $rows = DB::table('botcake_chats')->where('page_id', $pageId)->where('received_at', '>=', $a)->where('received_at', '<', $b)
            ->orderBy('received_at')->orderBy('id')->select(['id', 'psid', 'received_at', 'payload'])->cursor();
        foreach ($rows as $c) {
            if (!ctype_digit((string) $c->psid) || self::notOwn((array) (json_decode((string) $c->payload, true) ?: []))) continue;
            yield $c;
        }
    }

    private static function notOwn(array $payload): bool
    {
        return !empty($payload['_ignored']) || !empty($payload['_standby']) || !empty($payload[ChatbotInbound::AD_OPEN]);
    }

    /** "page:psid" of the customers with an event of $type since $since (type + created_at index). */
    private static function eventKeys(string $type, string $since): array
    {
        $out = [];
        foreach (Company::scope(DB::table('chatbot_events'), 'page_id', null, 'id')->where('type', $type)->where('created_at', '>=', $since)->select(['page_id', 'psid'])->cursor() as $e) {
            $out[$e->page_id . ':' . $e->psid] = true;
        }

        return $out;
    }

    /** A cache or lock key of the current company's job state: today's key for the server's default company. */
    private static function key(string $part): string
    {
        return self::KEY . $part . Company::cacheSuffix();
    }

    /** [$from, $to) an hour at a time. */
    private static function hours(string $from, string $to): \Generator
    {
        for ($a = $from, $t = strtotime($from); $a < $to; $a = $b) {
            $t += 3600;
            $b = min(date('Y-m-d H:i:s', $t), $to);
            yield [$a, $b];
        }
    }

    private static function check(float $deadline): void
    {
        if (microtime(true) > $deadline) throw new MissedRepliesTooSlow('The preview is over its time budget.');
    }
}
