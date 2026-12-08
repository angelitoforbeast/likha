<?php

namespace Tests\Feature\Chatblast\Legacy;

use App\Models\BotcakeMessage;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The History queries of App\Http\Controllers\ChatblastController from before spec 362 (commit 9ac409c6): str,
 * historyChip, range, ordered and filtered (lines 66-70, 40-43, 351-406, the To send branch left out), and the parts
 * of list (lines 118-136) and retryFailed (line 261) that read botcake_messages for the History view. The query
 * expressions are copied character for character; list's two queries are split out (countQuery, rowsQuery, with
 * ->select($columns) where list had ->get($columns), the same SQL) so the MySQL perf test can EXPLAIN them. Only the
 * class around them, the History-only return values and this note are new.
 * The spec 362 tests run these and the controller side by side on the same rows.
 */
class ChatblastHistoryBefore362
{
    public const PER_PAGE = 100;
    public const STATUSES = ['ready', 'no_psid', 'no_config', 'queued', 'sending', 'sent', 'failed', 'field_mismatch', 'skipped', 'unknown'];
    public const HISTORY = ['sent', 'failed', 'field_mismatch', 'skipped', 'no_psid', 'no_config', 'unknown'];
    public const HISTORY_CHIPS = [
        'sent' => ['sent', 'unknown'], 'failed' => ['failed', 'field_mismatch'], 'skipped' => ['skipped'],
        'no_psid' => ['no_psid'], 'no_config' => ['no_config'],
    ];
    private const MAX_DAYS = 92;

    /**
     * What list() answered for view=history, without the parts that do not read the History rows (state, test PSID,
     * the J&T status of each row): the grouped count rows, counts, total, page and the ids of the listed rows in order.
     */
    public function list(Request $request): array
    {
        $grouped = $this->countQuery($request)->get();
        $sum = fn ($rows, string $key) => $rows->groupBy($key)->map(fn ($g) => (int) $g->sum('n'))->sortKeys()->all();
        $counts = $sum($grouped, 'status');
        $total  = array_sum(array_intersect_key($counts, array_flip($this->historyChip($request))));
        $page   = max(1, (int) $this->str($request, 'p', 6));

        $rows = $this->rowsQuery($request)->get();

        return [
            'grouped' => $grouped->map(fn ($g) => [$g->status, $g->kind, $g->page_name, (int) $g->n])->sort()->values()->all(),
            'counts' => $counts, 'total' => $total, 'page' => $page, 'ids' => $rows->pluck('id')->all(),
        ];
    }

    /** The count query list() ran (not run here). */
    public function countQuery(Request $request)
    {
        return $this->filtered($request, false)
            ->selectRaw('status, kind, page_name, COUNT(*) AS n')->groupBy('status', 'kind', 'page_name');
    }

    /** The rows query list() ran (not run here). */
    public function rowsQuery(Request $request)
    {
        $page = max(1, (int) $this->str($request, 'p', 6));

        return $this->ordered($this->filtered($request, true), $this->historyChip($request))->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE)
            ->select(['id', 'created_at', 'page_name', 'kind', 'day', 'version', 'fb_name', 'waybill', 'jnt_status', 'psid', 'text', 'status', 'reason', 'attempts', 'last_http', 'sent_at', 'is_test']);
    }

    /** The ids "Retry failed" handed to the sender (queueAll's chunkById, in the same order). */
    public function retryIds(Request $request): array
    {
        $ids = [];
        $this->filtered($request, false, 'history')->whereIn('status', ['failed', 'field_mismatch'])->where('kind', '<>', \App\Services\Broadcast::KIND)
            ->select('id')->chunkById(500, function ($rows) use (&$ids) { array_push($ids, ...$rows->pluck('id')->all()); });

        return $ids;
    }

    private function str(Request $request, string $key, int $max = 255): string
    {
        $v = $request->input($key);
        return is_scalar($v) ? mb_substr(trim((string) $v), 0, $max) : '';
    }

    private function historyChip(Request $request): array
    {
        return self::HISTORY_CHIPS[$this->str($request, 'status', 30)] ?? self::HISTORY_CHIPS['sent'];
    }

    private function range(Request $request): array
    {
        $date = fn (string $key) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->str($request, $key, 10)) ? Carbon::parse($this->str($request, $key, 10), 'Asia/Manila') : null;
        $to   = ($date('to') ?? Carbon::now('Asia/Manila'))->endOfDay();
        $from = ($date('from') ?? $to->copy())->startOfDay();
        if ($from->gt($to)) $from = $to->copy()->startOfDay();
        if ($from->diffInDays($to) > self::MAX_DAYS) $from = $to->copy()->subDays(self::MAX_DAYS)->startOfDay();

        return [$from, $to];
    }

    private function ordered($q, ?array $chip)
    {
        if ($chip === null) return $q->orderByDesc('id');
        if ($chip === self::HISTORY_CHIPS['sent']) {
            DB::getDriverName() === 'pgsql' ? $q->orderByRaw('sent_at DESC NULLS LAST') : $q->orderByDesc('sent_at');
        } else {
            $q->orderByDesc('updated_at');
        }

        return $q->orderByDesc('id');
    }

    private function filtered(Request $request, bool $withStatus, ?string $view = null)
    {
        $view ??= $this->str($request, 'view', 10) === 'history' ? 'history' : 'send';
        if ($view === 'send') {
            throw new \LogicException('History only: the To send view is not part of spec 362.');
        } else {
            [$from, $to] = $this->range($request);
            $q = BotcakeMessage::whereIn('status', self::HISTORY)->where(fn ($w) => $w
                ->where(fn ($s) => $s->where('status', 'sent')->whereBetween('sent_at', [$from, $to]))
                ->orWhere(fn ($o) => $o->where('status', '<>', 'sent')->whereBetween('updated_at', [$from, $to])));
        }

        if (($page = $this->str($request, 'page')) !== '') $q->where('page_name', $page);
        if (($kind = $this->str($request, 'kind', 30)) !== '') $q->where('kind', $kind);
        if ($withStatus && $view === 'history') $q->whereIn('status', $this->historyChip($request));
        elseif ($withStatus && in_array($status = $this->str($request, 'status'), self::STATUSES, true)) $q->where('status', $status);
        if (($s = $this->str($request, 'q', 100)) !== '') {
            $q->where(fn ($w) => $w->where('waybill', $s)->orWhere('fb_name', 'like', addcslashes($s, '%_\\') . '%'));
        }

        return $q;
    }
}
