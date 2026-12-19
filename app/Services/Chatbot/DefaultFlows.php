<?php

namespace App\Services\Chatbot;

use App\Models\ChatbotFlow;
use App\Models\PageSetting;
use App\Services\PageSettings;
use App\Support\Company;
use App\Support\PageType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Spec 441: the default flow of each business type (Orders, Appointments), picked by the platform admins on
 * /platform/page-defaults from the flow editor's published flows. A page with its own linked flow (chatbot.flow_id) runs
 * it; a page with none runs the default flow of its type (PageType::of: its own Type, else its company's business type,
 * read in the page's own company). Nothing here writes or reads a page's own rows to pick it.
 *
 * Storage (no new table, the precedent of the platform's own settings): page_settings rows of the server's reserved
 * settings page (Company::ALL_PAGE, `_all`, which every page list, grid and Changes screen leaves out) under the provider
 * PROVIDER, the key `<type>.flow.<yyyymmdd>` (the effective date, Manila) and the flow id as the value. One active row per
 * type and date; a save of the same date makes the old row inactive (replaced_at, replaced_by), so every change stays as
 * history. Rows of any other key shape under the provider (the text defaults of spec 437) are ignored. Platform-wide: the
 * same defaults for every company of the server.
 *
 * The version in use on a day is the latest with an effective date on or before that day (00:00 Manila); a later one is
 * scheduled. A default whose flow is gone (or was never published) applies to no page; the screen says so (441-10: the
 * flow editor also refuses to delete a flow that is a default, in use or scheduled).
 */
final class DefaultFlows
{
    public const PAGE = Company::ALL_PAGE;
    public const PROVIDER = 'page_default';
    public const TZ = 'Asia/Manila';
    public const HISTORY_LIMIT = 200;

    /** What a page runs (the Overview and the APIs' `source`). */
    public const OWN = 'own';
    public const DEFAULT = 'default';
    public const NONE = 'none';

    public static function key(string $type, string $from): string
    {
        return $type . '.flow.' . str_replace('-', '', $from);
    }

    /** @return array{type: string, from: string}|null */
    public static function parse(string $key): ?array
    {
        if (!preg_match('/^(orders|appointments)\.flow\.(\d{4})(\d{2})(\d{2})$/', $key, $m)) return null;

        return ['type' => $m[1], 'from' => $m[2] . '-' . $m[3] . '-' . $m[4]];
    }

    /** Today in Manila (Y-m-d). */
    public static function today(): string
    {
        return now(self::TZ)->toDateString();
    }

    /**
     * Every active version: type => list of {from, flow_id, id}, oldest effective date first. Read through PageSettings
     * (the `_all` page's cached map), so a reply reads nothing more while no default is set.
     * @return array<string, array<int, array{from: string, flow_id: int, id: int}>>
     */
    public static function versions(): array
    {
        try {
            $rows = app(PageSettings::class)->allWithIds(self::PAGE, self::PROVIDER);
        } catch (Throwable) {
            return []; // no settings table (a bare test database)
        }
        $out = [];
        foreach ($rows as $key => $r) {
            $p = self::parse((string) $key);
            $v = trim((string) $r['value']);
            if ($p === null || !ctype_digit($v)) continue;
            $out[$p['type']][] = ['from' => $p['from'], 'flow_id' => (int) $v, 'id' => (int) $r['id']];
        }
        foreach ($out as &$list) usort($list, fn ($a, $b) => strcmp($a['from'], $b['from']));
        unset($list);

        return $out;
    }

    /** The version of $type in use on $day (default today), or null. @return array{from: string, flow_id: int, id: int}|null */
    public static function inUse(string $type, ?string $day = null, ?array $versions = null): ?array
    {
        $day ??= self::today();
        $pick = null;
        foreach (($versions ?? self::versions())[$type] ?? [] as $v) if ($v['from'] <= $day) $pick = $v;

        return $pick;
    }

    /** The versions of $type that start after $day. @return array<int, array{from: string, flow_id: int, id: int}> */
    public static function scheduled(string $type, ?string $day = null, ?array $versions = null): array
    {
        $day ??= self::today();

        return array_values(array_filter(($versions ?? self::versions())[$type] ?? [], fn ($v) => $v['from'] > $day));
    }

    /** A flow that can run as a default: it exists and was published. */
    public static function runnable(?ChatbotFlow $flow): bool
    {
        return $flow !== null && $flow->published_at !== null && is_array($flow->graph);
    }

    /**
     * The default flow of $type on $day, with its date: {flow, since, type}, or null (none set, or its flow is gone or
     * was never published). The flow from BotConfigCache, as a page's own.
     * @return array{flow: ChatbotFlow, since: string, type: string}|null
     */
    public static function forType(string $type, ?string $day = null, ?array $versions = null): ?array
    {
        $v = self::inUse($type, $day, $versions);
        if ($v === null) return null;
        $flow = BotConfigCache::flow($v['flow_id']);

        return self::runnable($flow) ? ['flow' => $flow, 'since' => $v['from'], 'type' => $type] : null;
    }

    /**
     * THE resolution for a page with no linked flow of its own: the default flow of the page's type today, or null. The
     * page's type is read only while a default is set (nothing more is read otherwise).
     * @return array{flow: ChatbotFlow, since: string, type: string}|null
     */
    public static function forPage(string $page): ?array
    {
        $versions = self::versions();
        if (!$versions) return null;

        return self::forType(PageType::of($page), null, $versions);
    }

    /**
     * What a page runs (the Overview and the APIs): its own linked flow, the default of its type, or none.
     * $ownId: the page's chatbot.flow_id when read already.
     * @return array{source: string, flow_id: ?int, name: ?string, type: ?string, type_label: ?string, since: ?string}
     */
    public static function inUseFor(string $page, ?string $ownId = null): array
    {
        $ownId ??= trim((string) app(PageSettings::class)->get($page, \App\Services\ChatbotFields::PROVIDER, 'flow_id'));
        if (ctype_digit(trim($ownId))) {
            $own = BotConfigCache::flow((int) $ownId);

            return ['source' => self::OWN, 'flow_id' => (int) $ownId, 'name' => $own?->name, 'type' => null, 'type_label' => null, 'since' => null];
        }
        $d = self::forPage($page);
        if ($d === null) return ['source' => self::NONE, 'flow_id' => null, 'name' => null, 'type' => null, 'type_label' => null, 'since' => null];

        return ['source' => self::DEFAULT, 'flow_id' => (int) $d['flow']->id, 'name' => (string) $d['flow']->name, 'type' => $d['type'],
            'type_label' => PageType::TYPES[$d['type']] ?? $d['type'], 'since' => $d['since']];
    }

    /**
     * The defaults that name $flowId, in use or scheduled: "Orders pages (since 2026-12-20)", for the flow editor's refusal
     * to delete it. @return list<string>
     */
    public static function namedBy(int $flowId): array
    {
        $versions = self::versions();
        $out = [];
        foreach (array_keys(PageType::TYPES) as $type) {
            $in = self::inUse($type, null, $versions);
            if ($in && $in['flow_id'] === $flowId) $out[] = PageType::TYPES[$type] . ' pages (since ' . $in['from'] . ')';
            foreach (self::scheduled($type, null, $versions) as $s) if ($s['flow_id'] === $flowId) $out[] = PageType::TYPES[$type] . ' pages (from ' . $s['from'] . ')';
        }

        return $out;
    }

    // ---- The platform screen ----

    /**
     * The flows an admin can pick: every published flow, by name. @return list<array{id: int, name: string}>
     */
    public static function choices(): array
    {
        if (!Schema::hasTable('chatbot_flows')) return [];

        return ChatbotFlow::whereNotNull('published_at')->orderBy('name')->limit(2000)->get(['id', 'name'])
            ->map(fn ($f) => ['id' => (int) $f->id, 'name' => (string) $f->name])->all();
    }

    /** Why the default version $v applies to no page, or null (its flow was deleted or never published). */
    public static function problem(?array $v): ?string
    {
        if ($v === null) return null;
        $flow = Schema::hasTable('chatbot_flows') ? ChatbotFlow::find($v['flow_id']) : null;
        if ($flow === null) return 'Flow #' . $v['flow_id'] . ' was deleted: this default does not apply to any page. Pick another flow.';
        if (!self::runnable($flow)) return '"' . $flow->name . '" is not published: this default does not apply to any page. Publish it or pick another flow.';

        return null;
    }

    /**
     * Saves a version: flow $flowId from $from (Y-m-d, today or later). The same type and date again replaces that version
     * (the old row stays as history). @return ?string the refusal, or null when saved
     */
    public static function save(mixed $type, mixed $flowId, mixed $from, ?int $by): ?string
    {
        $type = self::type($type);
        if ($type === null) return 'Pick Orders or Appointments.';
        $id = is_scalar($flowId) ? trim((string) $flowId) : '';
        if (!ctype_digit($id) || (int) $id <= 0) return 'Pick a flow.';
        $flow = Schema::hasTable('chatbot_flows') ? ChatbotFlow::find((int) $id) : null;
        if ($flow === null) return 'That flow no longer exists. Pick another one.';
        if (!self::runnable($flow)) return '"' . $flow->name . '" is not published yet. Publish it in the flow editor first.';
        $from = self::date($from);
        if ($from === null) return 'Effective from: pick a date (YYYY-MM-DD).';
        if ($from < self::today()) return 'Effective from: today or a later date.';

        $key = self::key($type, $from);
        $value = (string) $flow->id;
        $status = DB::transaction(function () use ($key, $value, $by) {
            $current = self::rows()->where('key', $key)->where('active', true)->lockForUpdate()->orderByDesc('id')->get();
            $head = $current->first();
            if ($head && $current->count() === 1 && trim((string) $head->plainValue()) === $value) return 'unchanged';
            foreach ($current as $old) self::retire($old, $by);
            PageSetting::create(['page_name' => self::PAGE, 'provider' => self::PROVIDER, 'key' => $key, 'value' => $value,
                'is_secret' => false, 'active' => true, 'created_by' => $by]);

            return $current->isEmpty() ? 'created' : 'replaced';
        });
        PageSettings::forget(self::PAGE);
        if ($status !== 'unchanged') Log::notice('DEFAULT_FLOW_SAVED', ['type' => $type, 'flow' => (int) $value, 'from' => $from, 'by' => $by, 'status' => $status]);

        return null;
    }

    /**
     * Removes a version. A scheduled one (from after today): it does not start (Cancel). The one in use today: no default
     * from now on (it and every earlier version stop; a scheduled one still starts on its date). @return ?string the
     * refusal, or null when done
     */
    public static function remove(mixed $type, mixed $from, ?int $by): ?string
    {
        $type = self::type($type);
        if ($type === null) return 'Pick Orders or Appointments.';
        $from = self::date($from);
        $versions = self::versions();
        $dates = array_column($versions[$type] ?? [], 'from');
        $today = self::today();
        if ($from === null || !in_array($from, $dates, true)) return 'This default is not set.';
        if ($from <= $today && $from !== (self::inUse($type, null, $versions)['from'] ?? null)) return 'This default is no longer in use.';
        $stop = $from > $today ? [$from] : array_values(array_filter($dates, fn ($d) => $d <= $from));

        DB::transaction(function () use ($type, $stop, $by) {
            $keys = array_map(fn ($d) => self::key($type, $d), $stop);
            foreach (self::rows()->whereIn('key', $keys)->where('active', true)->lockForUpdate()->get() as $row) self::retire($row, $by);
        });
        PageSettings::forget(self::PAGE);
        Log::notice('DEFAULT_FLOW_REMOVED', ['type' => $type, 'from' => $from, 'by' => $by]);

        return null;
    }

    /**
     * Every saved version of $type, newest save first: its flow, effective date, who saved it and when, and its state
     * (in_use, scheduled, earlier = replaced by a later date, replaced = saved again for the same date, removed).
     * @return array<int, array<string, mixed>>
     */
    public static function history(string $type): array
    {
        if (!isset(PageType::TYPES[$type])) return [];
        $rows = self::rows()->where('key', 'like', $type . '.flow.%')->orderByDesc('id')->limit(5000)->get()
            ->filter(fn ($r) => self::parse((string) $r->key) !== null)->take(self::HISTORY_LIMIT)->values();
        $users = DB::table('users')->whereIn('id', $rows->pluck('created_by')->merge($rows->pluck('replaced_by'))->filter()->unique()->values()->all())->pluck('name', 'id');
        $flowIds = $rows->map(fn ($r) => (int) $r->plainValue())->filter()->unique()->values()->all();
        $names = Schema::hasTable('chatbot_flows') ? ChatbotFlow::whereIn('id', $flowIds)->pluck('name', 'id') : collect();
        $inUse = self::inUse($type)['id'] ?? null;
        $today = self::today();
        $last = [];
        $out = [];
        foreach ($rows->sortBy('id') as $r) {
            $from = self::parse((string) $r->key)['from'];
            $state = match (true) {
                (bool) $r->active && (int) $r->id === $inUse => 'in_use',
                (bool) $r->active && $from > $today => 'scheduled',
                (bool) $r->active => 'earlier',
                default => 'removed',
            };
            // An inactive row with a later save of the same date was replaced by it, not removed.
            if (isset($last[$r->key]) && $out[$last[$r->key]]['state'] === 'removed') $out[$last[$r->key]]['state'] = 'replaced';
            $last[$r->key] = (int) $r->id;
            $fid = (int) $r->plainValue();
            $out[(int) $r->id] = ['id' => (int) $r->id, 'from' => $from, 'flow_id' => $fid, 'flow' => isset($names[$fid]) ? (string) $names[$fid] : 'Flow #' . $fid . ' (deleted)', 'state' => $state,
                'saved_at' => $r->created_at?->timezone(self::TZ)->format('Y-m-d H:i'), 'saved_by' => $r->created_by ? (string) ($users[$r->created_by] ?? 'user #' . $r->created_by) : null,
                'ended_at' => $r->active ? null : $r->replaced_at?->timezone(self::TZ)->format('Y-m-d H:i'),
                'ended_by' => !$r->active && $r->replaced_by ? (string) ($users[$r->replaced_by] ?? 'user #' . $r->replaced_by) : null];
        }

        return array_values(array_reverse($out));
    }

    /** The rows of the defaults (any state, any key shape). */
    private static function rows()
    {
        return PageSetting::where('page_name', self::PAGE)->where('provider', self::PROVIDER);
    }

    private static function retire(PageSetting $row, ?int $by): void
    {
        $row->update(['active' => false, 'replaced_at' => now()] + ($by && Schema::hasColumn('page_settings', 'replaced_by') ? ['replaced_by' => $by] : []));
    }

    private static function type(mixed $v): ?string
    {
        $v = is_string($v) ? mb_strtolower(trim($v)) : '';

        return isset(PageType::TYPES[$v]) ? $v : null;
    }

    private static function date(mixed $v): ?string
    {
        if (!is_string($v) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($v), $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return null;

        return trim($v);
    }
}
