<?php

namespace App\Http\Controllers;

use App\Models\BotcakeChat;
use App\Services\MetaAds\AdPages;
use App\Services\OrderEncode\OrderChannels;
use App\Services\OrderEncode\OrderPages;
use App\Support\ChatblastNav;
use App\Support\Company;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Spec 368c merge, integration item 7: "Pages without a page ID". For the signed-in user's company, over the last DAYS
 * days, every name used in orders (OrderPages::unlisted, order channels left out) or in ad rows (AdPages::missingPages)
 * that has no active Facebook page id (botcake/page_id). One row per name: orders and last order date, ad rows and last
 * ad day, and why ("not in page settings", "page id turned off", "no page id"). Each row links to the page's page
 * settings, and a name can be marked as an order channel (OrderChannels). UI only: no table or column of its own.
 * Access: the Page Settings gate (CEO, or a role checked for Page Settings in /owner/nav-settings); 404 for anyone else.
 */
class PagesWithoutPageIdController extends Controller
{
    public const DAYS = 60;
    public const LIMIT = 500;
    public const NOT_IN_SETTINGS = 'not in page settings';
    public const TURNED_OFF = 'page id turned off';
    public const NO_PAGE_ID = 'no page id';
    private const CAP_MS = 15000;

    public function index()
    {
        $this->checkAccess();
        $co = Company::current();

        return view('page_settings.without-page-id', [
            'rows' => $this->rows($co),
            'channels' => OrderChannels::text($co),
            'label' => OrderChannels::LABEL,
            'days' => self::DAYS,
        ]);
    }

    /** Saves the company's channel list (the same list as the field on /order-encode/final). */
    public function saveChannels(Request $request)
    {
        $this->checkAccess();
        $data = $request->validate(['channels' => ['nullable', 'string', 'max:2000']]);
        OrderChannels::set((string) ($data['channels'] ?? ''));

        return redirect()->route('page-settings.without-page-id')->with('status', 'Order channels saved.');
    }

    /** Adds $prefix (the name's first word, or the whole name) to the company's channel list; the name drops off the list. */
    public function markChannel(Request $request)
    {
        $this->checkAccess();
        $data = $request->validate(['name' => ['required', 'string', 'max:255'], 'prefix' => ['required', 'string', 'max:255']]);
        $prefix = Company::pageKey($data['prefix']);
        if ($prefix === '' || str_contains($prefix, ',') || !OrderChannels::matches([$prefix], $data['name'])) {
            return redirect()->route('page-settings.without-page-id')
                ->withErrors(['prefix' => 'The channel must be the start of "' . $data['name'] . '" (a whole word) or the whole name.']);
        }
        $list = OrderChannels::prefixes();
        if (!in_array($prefix, $list, true)) $list[] = $prefix;
        OrderChannels::set(implode(',', $list));

        return redirect()->route('page-settings.without-page-id')->with('status', '"' . $prefix . '" is now an order channel.');
    }

    /**
     * One row per name of company $co.
     * @return list<array{name: string, page_id: ?string, orders: int, last_order: ?string, ad_rows: int, last_ad_day: ?string, status: string}>
     */
    private function rows(string $co): array
    {
        $active = [];
        foreach (BotcakeChat::pageMap() as $id => $name) $active[Company::pageKey((string) $name)] = (string) $id;

        $out = [];
        $add = function (string $name, ?string $pageId) use (&$out): string {
            $key = Company::pageKey($name);
            $out[$key] ??= ['name' => trim($name), 'page_id' => $pageId, 'orders' => 0, 'last_order' => null, 'ad_rows' => 0, 'last_ad_day' => null, 'status' => ''];
            if ($out[$key]['page_id'] === null) $out[$key]['page_id'] = $pageId;

            return $key;
        };
        foreach ($this->capped(fn () => OrderPages::unlisted(self::LIMIT, $co, self::DAYS)) as $r) {
            if (isset($active[Company::pageKey($r['page'])])) continue; // the page got its page id since
            $k = $add((string) $r['page'], null);
            $out[$k]['orders'] += (int) $r['orders'];
            $out[$k]['last_order'] = max((string) $out[$k]['last_order'], (string) $r['last_seen']) ?: null;
        }
        foreach ($this->capped(fn () => AdPages::missingPages($co, self::DAYS)) as $r) {
            if (isset($active[Company::pageKey($r['page_name'])])) continue;
            $k = $add((string) $r['page_name'], $r['page_id']);
            $out[$k]['ad_rows'] += (int) $r['rows'];
            $out[$k]['last_ad_day'] = max((string) $out[$k]['last_ad_day'], (string) ($r['last_day'] ?? '')) ?: null;
        }
        if ($out === []) return [];

        // Why: one read of the page settings' page id rows that are off, and one of the page names in page settings.
        $off = DB::table('page_settings')->where('provider', 'botcake')->where('key', 'page_id')->where('active', false)
            ->get(['page_name', 'value']);
        $offNames = $off->mapWithKeys(fn ($r) => [Company::pageKey($r->page_name) => true])->all();
        $offIds = $off->mapWithKeys(fn ($r) => [trim((string) $r->value) => true])->all();
        $known = DB::table('page_settings')->whereIn(DB::raw('LOWER(TRIM(page_name))'), array_map(fn ($r) => mb_strtolower(trim($r['name'])), $out))
            ->distinct()->pluck('page_name')->mapWithKeys(fn ($n) => [Company::pageKey($n) => true])->all();
        foreach ($out as $k => &$row) {
            $row['status'] = isset($offNames[$k]) || ($row['page_id'] !== null && isset($offIds[$row['page_id']])) ? self::TURNED_OFF
                : (isset($known[$k]) ? self::NO_PAGE_ID : self::NOT_IN_SETTINGS);
        }
        unset($row);
        $out = array_values($out);
        usort($out, fn ($a, $b) => [max((string) $b['last_order'], (string) $b['last_ad_day']), $a['name']] <=> [max((string) $a['last_order'], (string) $a['last_ad_day']), $b['name']]);

        return array_slice($out, 0, self::LIMIT);
    }

    /** $read with this connection's statement cap for the session (MySQL ms, MariaDB s), restored after. */
    private function capped(callable $read): array
    {
        $driver = DB::getDriverName();
        $var = match ($driver) { 'mysql' => 'max_execution_time', 'mariadb' => 'max_statement_time', default => null };
        if ($var === null) return (array) $read();
        $before = DB::selectOne("select @@SESSION.{$var} as v")->v ?? 0;
        DB::statement("SET SESSION {$var} = " . ($driver === 'mysql' ? self::CAP_MS : self::CAP_MS / 1000));
        try {
            return (array) $read();
        } finally {
            DB::statement("SET SESSION {$var} = " . (is_numeric($before) ? $before : 0));
        }
    }

    private function checkAccess(): void
    {
        $raw = Auth::user()?->employeeProfile?->role ?? Auth::user()?->role ?? '';
        if (!ChatblastNav::allowsPageSettings(preg_replace('/\s+/u', ' ', trim((string) $raw)))) abort(404);
    }
}
