<?php

namespace App\Services\MetaAds;

use App\Jobs\ProcessAdsManagerReportsUpload;
use App\Models\AppSetting;
use App\Models\UploadLog;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ang pagsulat ng Ads Manager report mula sa API sa ads_manager_reports (day + ad_id), sa parehong upsert ng XLSX upload
 * (kasama ang proteksyon na hindi bumababa ang spend, reach, …). Gumagana lang kapag naka-on ang write mode (CEO).
 * Bawat run ay isang upload_logs row (type ads_manager_api).
 */
class Sync
{
    public const WRITE_MODE = 'meta_ads.write_mode';
    public const SCHEDULE = 'meta_ads.schedule';
    public const INTERVAL = 'meta_ads.interval_minutes';
    public const INTERVAL_MIN = 15;
    public const INTERVAL_MAX = 1440;
    /** The withoutOverlapping window of the meta-ads:sync entry in routes/console.php. */
    public const OVERLAP_MINUTES = 120;
    /** Spec 374: minutes after a sync ends before "Sync now" can start another (each sync makes many Graph calls). */
    public const COOLDOWN_MINUTES = 15;
    /**
     * Ang mga ad account na binabasa: JSON {selected: [ID…], seen: [ID…]} (CEO, Marketing at Marketing - OIC ang pumipili).
     * Ang account na wala pa sa seen (bago) ay naka-check; ang inalisan ng check ay nananatiling wala. Walang naka-save =
     * lahat naka-check. Ang lumang anyo (listahan lang ng ID) = ang pili, at lahat ng account ay nakita na.
     * Lahat naka-uncheck = walang Sync; Compare = lahat.
     */
    public const ACCOUNTS = 'meta_ads.accounts';
    public const NO_ACCOUNTS = 'Choose the ad accounts first';
    public const DEFAULT_SCHEDULE = '10:00,15:00,18:45';
    public const LOG_TYPE = 'ads_manager_api';
    /**
     * Spec 431: the days a sync without its own dates reads, today included (Manila). The first of the day reads
     * FULL_DAYS; once one of those is done that day, later syncs read RECENT_DAYS, since most late changes land within
     * 2-3 days and the few 4-6 days later are caught by the next day's full sync. Fewer requests on the Meta app.
     */
    public const FULL_DAYS = 7;
    public const RECENT_DAYS = 3;

    /** Spec 373: the page lookups of the run in progress (its cache of ad id => page id and its API_MAX count). */
    private ?AdPages $adPages = null;

    public function __construct(private Connections $connections, private Insights $insights)
    {
    }

    public static function writeMode(): bool
    {
        return strtolower(trim((string) self::setting(self::WRITE_MODE))) === 'on';
    }

    public static function setWriteMode(bool $on): void
    {
        AppSetting::set(self::WRITE_MODE, $on ? 'on' : 'off');
    }

    /** Ang mga oras ng schedule (H:i, Manila). */
    public static function schedule(): array
    {
        $raw = trim((string) self::setting(self::SCHEDULE)) ?: self::DEFAULT_SCHEDULE;
        $out = [];
        foreach (explode(',', $raw) as $t) {
            $t = trim($t);
            if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) $out[] = $t;
        }
        sort($out);

        return array_values(array_unique($out));
    }

    public static function setSchedule(string $times): void
    {
        AppSetting::set(self::SCHEDULE, implode(',', array_map('trim', explode(',', $times))));
    }

    /**
     * Spec 323: minutes between automatic syncs, counted from the last sync's start (manual or automatic). When set it
     * replaces the schedule times. Off (null): empty, 0, or anything that is not a whole number from 15 to 1440, so a
     * bad stored value falls back to the few schedule times instead of hitting Meta more often.
     */
    public static function interval(): ?int
    {
        $raw = trim((string) self::setting(self::INTERVAL));
        if (!preg_match('/^\d+$/', $raw)) return null;
        $min = (int) $raw;

        return $min >= self::INTERVAL_MIN && $min <= self::INTERVAL_MAX ? $min : null;
    }

    /** null or 0 = off (the schedule times are used). */
    public static function setInterval(?int $minutes): void
    {
        AppSetting::set(self::INTERVAL, $minutes ? (string) $minutes : '');
    }

    /** The last sync: the newest ads_manager_api row by its start (created_at), whatever started it and however it ended. */
    public static function lastRun(): ?UploadLog
    {
        return UploadLog::where('type', self::LOG_TYPE)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /**
     * When the next interval sync is due: the minute of the last start plus the interval (whole minutes, so a start a
     * few seconds into 05:05 still makes 06:05 due on the 06:05 tick). No sync yet = due now. null = interval off.
     */
    public static function nextDue(): ?Carbon
    {
        $interval = self::interval();
        if ($interval === null) return null;
        $last = self::lastRun();

        return $last ? $last->created_at->copy()->timezone('Asia/Manila')->startOfMinute()->addMinutes($interval)
            : Carbon::now('Asia/Manila')->startOfMinute();
    }

    /**
     * Whether the scheduler tick at now starts an interval sync: the interval is due and no sync is still queued or
     * running. A run unfinished for longer than the scheduler's overlap window (routes/console.php, 120 min) is taken
     * as dead, so it does not block the syncs for good.
     */
    public static function intervalDue(): bool
    {
        $due = self::nextDue();
        $now = Carbon::now('Asia/Manila');
        if ($due === null || $now->copy()->startOfMinute()->lt($due)) return false;

        return !UploadLog::where('type', self::LOG_TYPE)->whereIn('status', ['queued', 'processing'])->whereNull('finished_at')
            ->where('created_at', '>', $now->copy()->subMinutes(self::OVERLAP_MINUTES))->exists();
    }

    /**
     * Spec 374: a sync still queued or running, as intervalDue() counts it (unfinished, younger than OVERLAP_MINUTES, so a
     * dead run does not block for good). null = none.
     */
    public static function running(): ?UploadLog
    {
        return UploadLog::where('type', self::LOG_TYPE)->whereIn('status', ['queued', 'processing'])->whereNull('finished_at')
            ->where('created_at', '>', Carbon::now('Asia/Manila')->subMinutes(self::OVERLAP_MINUTES))->orderByDesc('id')->first();
    }

    /**
     * Spec 374: why "Sync now" cannot start now, with the time it can (Manila): a sync is still queued or running, or one
     * ended less than COOLDOWN_MINUTES ago. null = it can. Scheduled syncs do not ask this (they skip a running sync only).
     * @return array{reason: string, until: ?Carbon}|null
     */
    public static function syncNowBlocked(): ?array
    {
        if (self::running() !== null) {
            return ['reason' => 'A Meta sync is running. Sync now can run again ' . self::COOLDOWN_MINUTES . ' min after it ends.', 'until' => null];
        }
        $ended = UploadLog::where('type', self::LOG_TYPE)->whereNotNull('finished_at')->max('finished_at');
        if ($ended === null) return null;
        $until = Carbon::parse($ended, config('app.timezone'))->addMinutes(self::COOLDOWN_MINUTES)->timezone('Asia/Manila');
        if (Carbon::now()->gte($until)) return null;

        return ['reason' => 'The last Meta sync ended less than ' . self::COOLDOWN_MINUTES . ' min ago. Sync now can run again at '
            . $until->format('g:i A') . '.', 'until' => $until];
    }

    /**
     * Spec 430: why the scheduled hourly run (meta-ads:hourly) skips now, by the same rule as Sync now: this company's sync
     * is queued or running, or one ended less than COOLDOWN_MINUTES ago. Both read Meta through the same app, and an
     * hourly run on top of a sync tripped its request limit, which made the sync skip accounts. A run unfinished for longer
     * than OVERLAP_MINUTES is dead and does not block (running()). null = it can run.
     */
    public static function hourlyBlocked(): ?string
    {
        $blocked = self::syncNowBlocked();
        if ($blocked === null) return null;

        return $blocked['until'] === null ? 'sync running' : 'sync just finished';
    }

    /** The next automatic sync for the page, Manila: the due time, or the next tick when it is already due. */
    public static function nextRun(): ?Carbon
    {
        $due = self::nextDue();
        if ($due === null) return null;
        $tick = Carbon::now('Asia/Manila')->startOfMinute()->addMinute();

        return $due->lt($tick) ? $tick : $due;
    }

    /**
     * @param list<string>|null $current ang mga account ID ng lahat ng connection (null = basahin ngayon)
     * @return list<string> ang mga naka-check na ad account ID (ayos, walang ulit)
     */
    public static function accounts(?array $current = null): array
    {
        $current ??= self::current();
        $state = self::accountState();
        if ($state === null) return $current;

        return self::ids(array_merge($state['selected'], array_diff($current, $state['seen'] ?? $current)));
    }

    /** Ang pili ay eksaktong $ids; ang lahat ng account ngayon (at ang nakita na dati) ay "seen". */
    public static function setAccounts(array $ids, ?array $current = null): void
    {
        $seen = array_merge(self::accountState()['seen'] ?? [], $current ?? self::current());
        AppSetting::set(self::ACCOUNTS, json_encode(['selected' => self::ids($ids), 'seen' => self::ids($seen)]));
    }

    /** @return list<string> ang mga account ID ng lahat ng connection */
    public static function current(?array $connections = null): array
    {
        return self::ids(array_map('strval', array_keys(app(Connections::class)->accounts($connections))));
    }

    /** @return array{selected: list<string>, seen: list<string>|null}|null null = walang naka-save; seen null = lumang anyo */
    private static function accountState(): ?array
    {
        $v = json_decode((string) self::setting(self::ACCOUNTS), true);
        if (!is_array($v)) return null;
        if (array_is_list($v)) return ['selected' => self::ids($v), 'seen' => null];

        return ['selected' => self::ids((array) ($v['selected'] ?? [])), 'seen' => self::ids((array) ($v['seen'] ?? []))];
    }

    /** Ang bagong account (wala pa sa seen) ay isinusulat sa selected at seen, para manatili ang check hanggang alisin. */
    private static function rememberNew(array $current, array $selected): void
    {
        $state = self::accountState();
        if ($state === null || $state['seen'] === null || array_diff($current, $state['seen'])) self::setAccounts($selected, $current);
    }

    /**
     * Ang bagong pili (web at meta-ads:accounts): tanggap lang ang ID na nasa isang connection. Kapag tama, isinusulat at
     * itinatala (before / after). @return list<string> ang mga ID na hindi kilala (walang isinulat kapag may laman)
     */
    public function chooseAccounts(array $ids, ?int $userId): array
    {
        $ids     = self::ids($ids);
        $unknown = array_values(array_diff($ids, array_map('strval', array_keys($this->connections->accounts()))));
        if ($unknown) return $unknown;

        $before = self::accounts();
        self::setAccounts($ids);
        Connections::event('ad accounts: ' . count($ids) . ' selected (was ' . count($before) . ')', $userId, ['before' => $before, 'after' => $ids]);

        return [];
    }

    /** @return list<string> */
    public static function ids(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($id) => trim((string) $id), $ids), fn ($id) => $id !== '')));
        sort($ids);

        return $ids;
    }

    /** from..to (Y-m-d). Default: ang huling 7 araw kasama ngayon (Manila), gaya ng export na inu-upload. */
    public static function range(?string $from, ?string $to): array
    {
        $today = Carbon::now('Asia/Manila')->startOfDay();
        $t = $to ? Carbon::parse($to, 'Asia/Manila') : $today->copy();
        $f = $from ? Carbon::parse($from, 'Asia/Manila') : $t->copy()->subDays(self::FULL_DAYS - 1);
        if ($f->gt($t)) $f = $t->copy();
        if ($f->diffInDays($t) > 30) $f = $t->copy()->subDays(30);

        return [$f->format('Y-m-d'), $t->format('Y-m-d')];
    }

    /**
     * Spec 431: the days a sync reads (meta-ads:sync, scheduled or not, and Sync now). Its own from / to are read as
     * range() reads them. Without them: today and the RECENT_DAYS - 1 days before once a full sync of this company is
     * done today, else the FULL_DAYS ending today.
     */
    public static function syncRange(?string $from, ?string $to): array
    {
        if ($from || $to) return self::range($from, $to);
        $today = Carbon::now('Asia/Manila')->startOfDay();
        $days  = self::fullSyncDoneToday() ? self::RECENT_DAYS : self::FULL_DAYS;

        return [$today->copy()->subDays($days - 1)->format('Y-m-d'), $today->format('Y-m-d')];
    }

    /**
     * Spec 431: a sync of the FULL_DAYS ending today (Manila) started today and ended done. Partial or failed does not
     * count, so the next sync reads the full days again. The upload log is per company (BelongsToCompany), so another
     * company's run does not count. Matched by the range in its name, with or without the day count (runs before 431).
     */
    public static function fullSyncDoneToday(): bool
    {
        $today = Carbon::now('Asia/Manila')->startOfDay();
        $range = $today->copy()->subDays(self::FULL_DAYS - 1)->format('Y-m-d') . ' to ' . $today->format('Y-m-d');

        return UploadLog::where('type', self::LOG_TYPE)->where('status', 'done')->whereNotNull('finished_at')
            ->where('created_at', '>=', $today->copy()->timezone(config('app.timezone')))
            ->where('original_name', 'like', 'Meta API %' . $range)->exists();
    }

    /** Spec 431: "3 days: 2026-12-17 to 2026-12-19", what a run reads, on its log, the run card and the queued message. */
    public static function rangeLabel(string $from, string $to): string
    {
        $n = count(self::days($from, $to));

        return $n . ($n === 1 ? ' day' : ' days') . ": {$from} to {$to}";
    }

    public static function startLog(string $from, string $to, ?int $userId): UploadLog
    {
        return UploadLog::create([
            // The range stays last: the CPP screen reads "<from> to <to>" at the end of the name.
            'type' => self::LOG_TYPE, 'disk' => 'api', 'path' => 'meta', 'original_name' => 'Meta API ' . self::rangeLabel($from, $to),
            'status' => 'queued', 'user_id' => $userId,
            'processed_rows' => 0, 'inserted' => 0, 'updated' => 0, 'skipped' => 0, 'error_rows' => 0,
        ]);
    }

    /**
     * Isang run: bawat naka-connect na tao, bawat piniling ad account niya (isang beses lang ang bawat account). 190 = expired ang
     * token ng taong iyon (Reconnect), tuloy ang iba; rate limit = laktaw ang account, "partial" ang run.
     */
    public function run(UploadLog $log, string $from, string $to): UploadLog
    {
        if (!self::writeMode()) {
            $log->update(['status' => 'failed', 'error_message' => 'Write mode is off.', 'finished_at' => now()]);
            return $log;
        }
        $log->update(['status' => 'processing', 'started_at' => now()]);
        $error = null;
        try {
            return $this->runAccounts($log, $from, $to);
        } catch (Throwable $e) {
            $error = $e;
            throw $e;
        } finally {
            self::endUnfinished($log, $error);
        }
    }

    private function runAccounts(UploadLog $log, string $from, string $to): UploadLog
    {
        $this->adPages = null; // a new run asks again (spec 373)
        $importer = new ProcessAdsManagerReportsUpload('');
        $problems = [];   // connection lines ("<who>: needs Reconnect")
        $accLines = [];   // account id => its one line: the days without data and the last error
        $seen     = [];
        $all      = $this->connections->all();
        $current  = self::current($all);
        $selected = self::accounts($current);
        if (!$selected) {
            $log->update(['status' => 'failed', 'error_message' => self::NO_ACCOUNTS, 'finished_at' => now()]);
            return $log;
        }
        self::rememberNew($current, $selected);
        $days     = self::days($from, $to);
        $progress = ['accounts_total' => count($selected), 'accounts_done' => 0, 'days_total' => count($days), 'account' => null];
        self::progress($log->id, $progress);
        $selected = array_flip($selected);
        $tot      = ['processed' => 0, 'inserted' => 0, 'updated' => 0, 'skipped' => 0, 'protected' => []];
        $missing  = []; // spec 368c amendment 4: the pages not in the page list (their rows are saved): page id => [page_id, page_name, rows]
        $refused  = []; // ang mga row na tinanggihan dahil may numerong bumaba (DataHealth)
        // Spec 352: the ads created in the sync's days, listed once per account (only once ad_catalog can keep the day).
        $withCreated = CreatedDay::enabled();

        foreach ($all as $c) {
            $who   = (string) ($c['fb_user_name'] ?? ('user ' . $c['user_id']));
            $token = $this->connections->token($c);
            if (($c['status'] ?? 'ok') === 'expired' || $token === null) {
                $problems[] = "{$who}: needs Reconnect";
                continue;
            }

            $synced = false;
            foreach ($c['ad_accounts'] ?? [] as $acc) {
                $accId = (string) ($acc['id'] ?? '');
                if ($accId === '' || isset($seen[$accId]) || !isset($selected[$accId])) continue;
                $progress['account'] = (string) ($acc['name'] ?? '') ?: "act_{$accId}";
                self::progress($log->id, $progress);

                $adCache = [];
                $noData  = [];
                $error   = null;
                $expired = false;
                $created = $withCreated ? $this->createdAds($accId, $from, $to, $token) : [];
                $adCache += $created; // their details are not asked again by the day's ad.id call
                foreach ($days as $i => $day) {
                    try {
                        $rows = $this->withPageNames($this->insights->dayRows($accId, $day, $token, $adCache));
                        $res  = $importer->importRows($rows['rows']);
                        $tot['processed'] += count($rows['rows']);
                        $tot['skipped']   += $res['skipped'];
                        $missing = AdPages::addMissing($missing, $rows['missing']);
                        $tot['inserted']  += $res['inserted'];
                        $tot['updated']   += $res['updated'];
                        foreach ($res['protected'] as $f => $n) $tot['protected'][$f] = ($tot['protected'][$f] ?? 0) + $n;
                        foreach ($res['refused'] as $x) $refused[] = ['account' => $x['account'] ?? $accId] + $x;
                        $seen[$accId] = true;
                        $synced = true;
                        // Rows so far, for the live status on the report page.
                        $log->update(['processed_rows' => $tot['processed'], 'inserted' => $tot['inserted'], 'updated' => $tot['updated'], 'skipped' => $tot['skipped']]);
                    } catch (GraphException $e) {
                        if ($e->tokenExpired()) {
                            $this->connections->update($c['ref'], ['status' => 'expired', 'last_error' => $e->getMessage()]);
                            $problems[] = "{$who}: token expired (Reconnect)";
                            $expired = true;
                            break;
                        }
                        if ($e->transient()) {
                            // Already tried again and as an async job: this day stays without data, the next day may work.
                            $noData[] = $day;
                            $error = $e->getMessage();
                            continue;
                        }
                        // A rate limit (after its waits), a block or a permanent error (400, permission) would answer the
                        // same for the other days, so they are not asked and are named as without data.
                        $noData = array_merge($noData, array_slice($days, $i));
                        $error = $e->rateLimited() ? 'rate limited, skipped' : $e->getMessage();
                        break;
                    } catch (Throwable $e) {
                        Log::error('MetaAds sync: account day failed', ['account' => $accId, 'day' => $day, 'error' => Graph::clean($e->getMessage())]);
                        $noData[] = $day;
                        $error = 'failed';
                    }
                }
                if ($created) $this->storeCreated($accId, $created);
                if ($expired) break; // the account may still be read through another connection, as before

                if ($noData) $accLines[$accId] = self::accountLine($accId, $noData, $days, (string) $error);
                else unset($accLines[$accId]); // read in full through this connection after another one failed
                $progress['accounts_done'] = min($progress['accounts_total'], $progress['accounts_done'] + 1);
                self::progress($log->id, $progress);
            }
            if ($synced) $this->connections->update($c['ref'], ['last_sync_at' => now()->toIso8601String()]);
        }

        $problems = array_merge($problems, array_values($accLines));
        self::progress($log->id, ['accounts_done' => $progress['accounts_total'], 'account' => null] + $progress);
        $log->update([
            'status'            => $problems ? 'partial' : 'done',
            'processed_rows'    => $tot['processed'],
            'inserted'          => $tot['inserted'],
            'updated'           => $tot['updated'],
            'skipped'           => $tot['skipped'],
            'protected_details' => $tot['protected'] ?: null,
            // One line per account (or per Facebook page not in the page list), so a long run reads as a short list.
            'error_message'     => ($problems || $missing) ? mb_substr(implode("\n", array_merge($problems, AdPages::lines($missing))), 0, 2000) : null,
            'finished_at'       => now(),
        ]);
        DataHealth::recordRefusals($log, 'sync', $refused);
        // Spec 368c amendment 4: a page added to the page list since the last run gives its rows of the last 60 days its name.
        try {
            AdPages::renameListed();
        } catch (Throwable $e) {
            Log::warning('MetaAds sync: page rename failed', ['error' => Graph::clean($e->getMessage())]);
        }
        if ($tot['inserted'] + $tot['updated'] > 0) {
            \App\Http\Controllers\OwnerPrivateController::bumpCacheVersion();
            // Spec 326: the days of this sync are read again by item-summary, the others stay kept.
            \App\Services\OwnerPrivate\SummaryDays::adsChanged($days);
        }

        return $log;
    }

    /**
     * Spec 352 S-352.2: the account's ads created from..to (Insights::createdAds). Best effort: a failure, or an answer
     * where Meta did not apply the created-time filter, is logged and the report sync goes on as before.
     * @return array<string, array> ad id => detail
     */
    private function createdAds(string $accId, string $from, string $to, string $token): array
    {
        try {
            $list = $this->insights->createdAds($accId, $from, $to, $token);
            if (!$list['honoured']) {
                Log::warning('MetaAds sync: Meta answered ads created outside the asked days; the list was not paged further', ['account' => $accId]);
            }
            if (!empty($list['capped'])) {
                Log::warning('MetaAds sync: the created ads list stopped at its page cap; later pages were not read',
                    ['account' => $accId, 'pages' => $list['calls'], 'ads' => count($list['ads'])]);
            }

            return $list['ads'];
        } catch (Throwable $e) {
            Log::warning('MetaAds sync: the created ads list failed', ['account' => $accId, 'error' => Graph::clean($e->getMessage())]);

            return [];
        }
    }

    /** Spec 352: a catalog row for each created ad not known yet; a known one only gets its creation day when missing. */
    private function storeCreated(string $accId, array $created): void
    {
        try {
            CreatedDay::store($this->insights->createdRows($accId, $created));
        } catch (Throwable $e) {
            Log::error('MetaAds sync: the created ads were not written', ['account' => $accId, 'error' => Graph::clean($e->getMessage())]);
        }
    }

    /** @return list<string> every day from..to (Y-m-d) */
    public static function days(string $from, string $to): array
    {
        $out = [];
        for ($d = Carbon::parse($from); $d->lte(Carbon::parse($to)); $d->addDay()) $out[] = $d->format('Y-m-d');

        return $out;
    }

    /**
     * "act_<id>: <reason>" for an account with days without data. A rate limit over the whole range keeps the short
     * "rate limited, skipped"; otherwise the days are named ("no data for Nov 12, Nov 13" or "Nov 11 to Nov 17").
     */
    public static function accountLine(string $accId, array $missing, array $days, string $error): string
    {
        $all = count($missing) === count($days);
        if ($all && $error === 'rate limited, skipped') return "act_{$accId}: {$error}";
        $fmt  = fn ($d) => Carbon::parse($d)->format('M j');
        $when = $all && count($days) > 2 ? $fmt($days[0]) . ' to ' . $fmt(end($days)) : implode(', ', array_map($fmt, $missing));

        return "act_{$accId}: no data for {$when} ({$error})";
    }

    public const PROGRESS_KEY = 'meta_ads.sync.progress.';

    /**
     * The live progress of a run (accounts done of total, the account being read), for the status poll. Kept in the
     * cache, which is the database on both sites, so the queue worker writes what the web request reads. Best effort:
     * the run never fails over it.
     */
    public static function progress(int $logId, ?array $set = null): ?array
    {
        try {
            if ($set !== null) Cache::put(self::PROGRESS_KEY . $logId, $set, now()->addHours(2));

            return Cache::get(self::PROGRESS_KEY . $logId);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Ang run na hindi natapos (may ibinato, o pinatay ng queue dahil sa timeout: tinatawag ng failed() ng job) ay "failed",
     * hindi naiiwang "processing" o "queued". Ang tapos na ay hindi ginagalaw.
     */
    public static function endUnfinished(UploadLog $log, ?Throwable $e): void
    {
        $log->refresh();
        if (!in_array($log->status, ['queued', 'processing'], true)) return;
        $log->update([
            'status'        => 'failed',
            'error_message' => 'Stopped: ' . ($e ? mb_substr(Graph::clean($e->getMessage()), 0, 500) : 'did not finish'),
            'finished_at'   => now(),
        ]);
    }

    /**
     * Spec 368c amendment 4: every row is kept (spend never disappears). A row of a page in the company's page list has
     * that page's name (Insights::map); any other row takes the name of an earlier row of the same ad, else "Page <page
     * id>", and its page is listed on the run log (AdPages::name). Spec 373: a row without a page id (an archived ad:
     * Meta's ads list leaves it out, so the sync has no detail for it) gets it as a file upload does: the ad's stored
     * page id, else Meta's answer for the ad (AdPages::resolve; one AdPages per run, so each ad is asked once, at most
     * API_MAX per run). @return array{rows: array, missing: array}
     */
    private function withPageNames(array $rows): array
    {
        $this->adPages ??= new AdPages(app(Graph::class), $this->connections);
        [$rows, $missing] = $this->adPages->resolve($rows);

        return ['rows' => $rows, 'missing' => $missing];
    }
    private static function setting(string $key): ?string
    {
        try {
            return AppSetting::get($key);
        } catch (Throwable) {
            return null; // wala pang app_settings table
        }
    }
}
