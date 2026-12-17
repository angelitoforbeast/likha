<?php

namespace App\Http\Controllers;

use App\Models\MacroOutput;
use App\Models\OrderEncode;
use App\Services\OrderEncode\Comparer;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/**
 * /order-encode (spec 130): ang paghahambing ng sariling encode ng Likha sa DATABASE row ng Google Sheet. Read-only.
 * Parehong access ng /owner/private: CEO, Marketing - OIC at Marketing.
 */
class OrderEncodeController extends Controller
{
    private function getNormalizedRole(): string
    {
        $raw = Auth::user()?->employeeProfile?->role ?? Auth::user()?->role ?? '';

        return preg_replace('/\s+/u', ' ', trim((string) $raw));
    }

    private function checkAccess(): void
    {
        // Spec 419-5: every marketing role (App\Support\Roles), as "Marketing - OIC", "Marketing Staff 1" and "Marketing" before.
        if (!\App\Support\AccountRoles::isCeoOrOwner($this->getNormalizedRole()) && !\App\Support\Roles::isMarketing($this->getNormalizedRole())) abort(404);
    }

    private function date(mixed $v, Carbon $default): Carbon
    {
        $s = is_string($v) ? trim($v) : '';
        $d = $s !== '' ? \DateTime::createFromFormat('!Y-m-d', $s) : false;

        return $d ? Carbon::instance($d) : $default;
    }

    public function index(Request $request)
    {
        $this->checkAccess();
        if (!Schema::hasTable('order_encodes')) abort(404);

        $to = $this->date($request->query('to'), now()->startOfDay());
        $from = $this->date($request->query('from'), $to->copy()->subDays(6));
        $page = trim((string) (is_string($request->query('page')) ? $request->query('page') : ''));
        $field = is_string($request->query('field')) && isset(Comparer::FIELDS[$request->query('field')]) ? $request->query('field') : '';
        $onlyDiff = (bool) $request->query('only_diff');
        $mode = $request->query('mode') === 'live' ? 'live' : 'shadow'; // live: ang mga order ng Encode order step (walang sheet na ihahambing)

        // Spec 368b: the orders of the user's company's pages.
        $base = \App\Support\Company::scope(OrderEncode::where('mode', $mode), 'page')
            ->where('created_at', '>=', $from->copy()->startOfDay())->where('created_at', '<=', $to->copy()->endOfDay())
            ->when($page !== '', fn ($q) => $q->where('page', $page));

        $stats = $this->stats(clone $base);

        $list = clone $base;
        if ($onlyDiff) {
            $list->where(fn ($q) => $q->where('compare_equal', false)->orWhere('compare_state', 'row_mismatch'));
        }
        if ($field !== '') {
            // Ang field na may pagkakaiba: ang hindi "same" sa compare ng field na iyon.
            $list->where('compare_state', 'done')->where('compare->' . $field, '!=', 'same');
        }
        $paginator = $list->orderByDesc('id')->simplePaginate(50)->withQueryString();

        return view('order-encode.index', [
            'stats' => $stats,
            'rows' => $this->rows(collect($paginator->items())),
            'paginator' => $paginator,
            'fields' => array_keys(Comparer::FIELDS),
            'filters' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'page' => $page, 'field' => $field, 'only_diff' => $onlyDiff, 'mode' => $mode],
            'pages' => \App\Support\Company::scope(OrderEncode::where('mode', $mode), 'page')->distinct()->orderBy('page')->pluck('page'),
        ]);
    }

    /** @return array<string, mixed> */
    private function stats($query): array
    {
        $s = ['orders' => 0, 'compared' => 0, 'equal' => 0, 'with_notes' => 0, 'waiting' => 0, 'sheet_not_done' => 0, 'row_mismatch' => 0, 'failed' => 0,
            'gpt_requests' => 0, 'with_usage' => 0, 'cost' => 0.0];
        $same = array_fill_keys(array_keys(Comparer::FIELDS), 0);
        $prices = (array) config('order_encode.prices');

        foreach ($query->get(['id', 'status', 'compare_state', 'compare_equal', 'compare', 'usage', 'sheet']) as $o) {
            $s['orders']++;
            if ($o->status === 'failed') $s['failed']++;
            elseif ($o->compare_state === 'done') {
                $s['compared']++;
                $s['equal'] += $o->compare_equal ? 1 : 0;
                if (!$o->compare_equal && !empty($o->sheet['notes'])) $s['with_notes']++;
                foreach ((array) $o->compare as $f => $r) if ($r === 'same' && isset($same[$f])) $same[$f]++;
            } elseif ($o->compare_state === 'sheet_not_done') $s['sheet_not_done']++;
            elseif ($o->compare_state === 'row_mismatch') $s['row_mismatch']++;
            else $s['waiting']++;

            if ($o->usage) {
                $s['with_usage']++;
                foreach ($o->usage as $model => $u) {
                    $p = $prices[$model] ?? $prices['default'] ?? ['in' => 0, 'out' => 0];
                    $s['gpt_requests'] += (int) ($u['requests'] ?? 0);
                    $s['cost'] += ((int) ($u['tokens_in'] ?? 0) * $p['in'] + (int) ($u['tokens_out'] ?? 0) * $p['out']) / 1e6;
                }
            }
        }
        $pct = fn (int $n, int $of) => $of > 0 ? round($n / $of * 100, 1) : null;
        $s['equal_pct'] = $pct($s['equal'], $s['compared']);
        $s['field_pct'] = array_map(fn ($n) => $pct($n, $s['compared']), $same);
        $s['calls_per_order'] = $s['with_usage'] > 0 ? $s['gpt_requests'] / $s['with_usage'] : null;
        $s['cost_per_order'] = $s['with_usage'] > 0 ? $s['cost'] / $s['with_usage'] : null;

        return $s;
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(\Illuminate\Support\Collection $orders): array
    {
        $ids = $orders->pluck('macro_output_id')->filter()->all();
        $stamps = $ids ? \App\Services\OrderEncode\OrderPages::scope(MacroOutput::whereIn('id', $ids), 'PAGE')->pluck('TIMESTAMP', 'id')->all() : [];

        return $orders->map(fn (OrderEncode $o) => $this->row($o, $stamps[$o->macro_output_id] ?? null))->all();
    }

    /** @return array<string, mixed> */
    private function row(OrderEncode $o, ?string $stamp = null): array
    {
        $out = (array) $o->outputs;
        $db = (array) ($o->sheet['database'] ?? []);
        $mirror = (array) ($o->sheet['mirrored'] ?? []);
        $cells = [];
        foreach (Comparer::FIELDS as $f => [$key, $at]) {
            $likha = $key === 'proceed' ? (($out['proceed'] ?? false) ? 'PROCEED' : '') : (string) ($out[$key] ?? '');
            $sheet = $at === 'O' ? ($mirror[0] ?? '') : ($at === 'P' ? ($mirror[1] ?? '') : ($db[$at] ?? ''));
            $cells[$f] = ['likha' => $likha, 'sheet' => (string) $sheet, 'result' => $o->compare[$f] ?? null];
        }

        $state = $o->status === 'failed' ? 'encode failed' : match ($o->compare_state) {
            'done' => $o->compare_equal ? 'equal' : 'different',
            'sheet_not_done' => 'sheet not done',
            'row_mismatch' => 'row mismatch',
            default => $o->status === 'done' ? 'waiting' : 'encoding',
        };

        return [
            'id' => $o->id, 'page' => $o->page, 'row' => $o->row_number, 'mode' => $o->mode, 'macro' => $this->macroLink($o, $stamp), 'at' => $o->created_at?->format('Y-m-d H:i'), 'state' => $state,
            'error' => $o->error, 'cells' => $cells,
            // ang mga tala ng live na order (hal. hindi tinanggap na ikalawang order) ay kasama ng mga tala ng compare
            'notes' => array_merge(array_values(array_intersect_key(Comparer::NOTES, array_flip((array) ($o->sheet['notes'] ?? [])))), array_map('strval', (array) ($o->input['live_notes'] ?? []))), 'title' => $this->title((array) $o->steps),
        ];
    }

    /** Ang live na order ay may link sa macro_output row nito (ang pahina ng araw ng order); wala kung hindi pa nagagawa. */
    private function macroLink(OrderEncode $o, ?string $stamp): ?array
    {
        if (!$o->macro_output_id) return null;
        // Ang araw ay galing sa TIMESTAMP ng macro_output row mismo ("HH:mm dd-MM-yyyy"); kung hindi mabasa, ang araw ng pagkakagawa.
        $d = $stamp ? \DateTime::createFromFormat('H:i d-m-Y', trim($stamp)) : false;

        return ['id' => $o->macro_output_id, 'url' => route('macro_output.index', ['date' => $d ? $d->format('Y-m-d') : $o->created_at?->toDateString()])];
    }

    /** Ang hover: bawat hakbang at tawag sa GPT sa isang linya (walang raw na sagot). */
    private function title(array $steps): string
    {
        return implode("\n", array_map(function ($s) {
            $line = ($s['step'] ?? '') . ': ' . ($s['status'] ?? '');
            if (!empty($s['model'])) $line .= ' (' . $s['model'] . ', ' . (int) ($s['tokens_in'] ?? 0) . '/' . (int) ($s['tokens_out'] ?? 0) . ' tokens, ' . (int) ($s['ms'] ?? 0) . ' ms)';

            return $line;
        }, $steps));
    }
}
