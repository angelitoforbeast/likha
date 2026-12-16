<?php

namespace App\Services\CompanyIsolation;

use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 415: the company of the rows every company shared before it (Boardroom agents and groups, Chatblast messages,
 * chatbot sequences), and the sequences used by more than one company.
 *
 * A row's company is host_scope (NULL = the server's own company, spec 368). Old rows are NULL. tagAll() runs once from
 * the 415 migration: with one active company (every server today) it reads and writes nothing; with two or more it gives
 * each NULL row of another company's use to that company:
 * - a sequence: the companies of the pages of its subscribers (any status), of the pages whose chatbot flow names it, and
 *   whose order-encode address question is it. One company: that company. Several: the server's own company when it is
 *   one of them, else the one with the most subscribers; the others keep it as a shared sequence (SEQUENCES_SHARED), so
 *   their subscribers, flows and address question keep working and they still see it with their own subscribers only;
 * - a message: the companies of the sequences (chatblast_campaigns) that send it; only one other company: that company.
 *   A message sent by sequences of several companies stays the server company's and is listed for every company whose
 *   sequences send it (ChatblastMessage::scopeOfCompany);
 * - an agent: the companies of the people whose meetings it sat in; only one other company: that company;
 * - a group: every agent of it is of one other company: that company.
 * A row of no use stays the server's own company's. Rows already tagged are never changed, so a second run changes nothing.
 * Sending reads every one of these rows by id, without the company, so no running sequence, message or meeting stops.
 */
final class SharedRows
{
    /** app_settings row: JSON {company: [sequence ids]} of the sequences a company uses but another company owns. */
    public const SEQUENCES_SHARED = 'chatbot.sequences.shared';

    /** Subscriptions are read in id ranges of this size (the table is large on a busy server). */
    private const CHUNK = 50000;

    /** @return array{sequences: list<array<string, mixed>>, messages: list<array<string, mixed>>, agents: list<array<string, mixed>>, groups: list<array<string, mixed>>} */
    public static function tagAll(bool $write = true): array
    {
        Company::flush();
        if (Company::single()) return ['sequences' => [], 'messages' => [], 'agents' => [], 'groups' => []];

        return [
            'sequences' => self::tagSequences($write),
            'messages' => self::tagMessages($write),
            'agents' => self::tagAgents($write),
            'groups' => self::tagGroups($write),
        ];
    }

    /**
     * Who uses each sequence: id => {name, host_scope, companies: {company: {subscribers, active, flows, address}}}.
     * Read only; bounded by id ranges on the subscriptions.
     *
     * @return array<int, array{name: string, host_scope: ?string, companies: array<string, array{subscribers: int, active: int, flows: int, address: bool}>}>
     */
    public static function sequenceUse(): array
    {
        if (!Schema::hasTable('chatbot_sequences')) return [];
        $out = [];
        $hasHost = Schema::hasColumn('chatbot_sequences', 'host_scope');
        foreach (DB::table('chatbot_sequences')->orderBy('id')->get(['id', 'name', ...($hasHost ? ['host_scope'] : [])]) as $s) {
            $out[(int) $s->id] = ['name' => (string) $s->name, 'host_scope' => $hasHost ? $s->host_scope : null, 'companies' => []];
        }
        $add = function (int $seq, ?string $co, string $what, int $n = 1) use (&$out) {
            if ($co === null || !isset($out[$seq])) return;
            $out[$seq]['companies'][$co] ??= ['subscribers' => 0, 'active' => 0, 'flows' => 0, 'address' => false];
            if ($what === 'address') $out[$seq]['companies'][$co]['address'] = true;
            else $out[$seq]['companies'][$co][$what] += $n;
        };

        if (Schema::hasTable('chatbot_sequence_subscriptions')) {
            $max = (int) DB::table('chatbot_sequence_subscriptions')->max('id');
            for ($from = 0; $from <= $max; $from += self::CHUNK) {
                $rows = DB::table('chatbot_sequence_subscriptions')->where('id', '>', $from)->where('id', '<=', $from + self::CHUNK)
                    ->selectRaw("sequence_id, page_id, COUNT(*) AS n, SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS a")
                    ->groupBy('sequence_id', 'page_id')->get();
                foreach ($rows as $r) {
                    $co = Company::ofPageId((string) $r->page_id);
                    $add((int) $r->sequence_id, $co, 'subscribers', (int) $r->n);
                    $add((int) $r->sequence_id, $co, 'active', (int) $r->a);
                }
            }
        }

        // The flows of each company's pages (page_settings chatbot flow_id) and the sequences their steps name.
        if (Schema::hasTable('chatbot_flows')) {
            $flowCompanies = [];
            foreach (DB::table('page_settings')->where('provider', 'chatbot')->where('key', 'flow_id')->where('active', true)->get(['page_name', 'value']) as $p) {
                $co = Company::ofPage((string) $p->page_name);
                if ($co !== null && ctype_digit(trim((string) $p->value))) $flowCompanies[(int) $p->value][$co] = true;
            }
            if ($flowCompanies !== []) {
                foreach (DB::table('chatbot_flows')->whereIn('id', array_keys($flowCompanies))->get(['id', 'graph', 'draft_graph']) as $f) {
                    $ids = [];
                    foreach ([$f->graph, $f->draft_graph] as $g) self::sequenceIdsIn(is_string($g) ? json_decode($g, true) : $g, $ids);
                    foreach (array_keys($ids) as $seq) foreach (array_keys($flowCompanies[(int) $f->id]) as $co) $add($seq, $co, 'flows');
                }
            }
        }

        // Each company's order-encode address question (its own setting).
        foreach (Company::active() as $co) {
            $seq = Company::as($co, fn () => app(\App\Services\OrderEncode\Settings::class)->addressSequence());
            if ($seq !== null) $add($seq, $co, 'address');
        }

        return $out;
    }

    /** @param array<int, true> $ids */
    private static function sequenceIdsIn(mixed $node, array &$ids): void
    {
        if (!is_array($node)) return;
        foreach ($node as $k => $v) {
            if ($k === 'sequence_id' && is_numeric($v) && (int) $v > 0) $ids[(int) $v] = true;
            elseif (is_array($v)) self::sequenceIdsIn($v, $ids);
        }
    }

    /** @return list<array{id: int, name: string, owner: string, shared_with: list<string>, companies: array<string, mixed>}> the sequences used by more than one company, and those given to another company */
    public static function tagSequences(bool $write = true): array
    {
        $default = Company::default();
        $report = [];
        $shared = $write ? self::sharedSequences() : [];
        foreach (self::sequenceUse() as $id => $s) {
            if ($s['host_scope'] !== null || $s['companies'] === []) continue;
            $cos = $s['companies'];
            if (isset($cos[$default])) $owner = $default;
            else {
                uksort($cos, fn ($a, $b) => [$s['companies'][$b]['subscribers'], $a] <=> [$s['companies'][$a]['subscribers'], $b]);
                $owner = (string) array_key_first($cos);
            }
            $others = array_values(array_diff(array_keys($s['companies']), [$owner]));
            if ($owner === $default && $others === []) continue;
            $report[] = ['id' => $id, 'name' => $s['name'], 'owner' => $owner, 'shared_with' => $others, 'companies' => $s['companies']];
            if (!$write) continue;
            if ($owner !== $default) DB::table('chatbot_sequences')->where('id', $id)->whereNull('host_scope')->update(['host_scope' => $owner]);
            foreach ($others as $co) $shared[$co] = array_values(array_unique([...($shared[$co] ?? []), $id]));
        }
        if ($write && $shared !== self::sharedSequences()) self::putShared($shared);

        return $report;
    }

    /** @return array<string, list<int>> company => the ids of the sequences it shares with their owner */
    public static function sharedSequences(): array
    {
        try {
            $v = json_decode((string) DB::table('app_settings')->where('key', self::SEQUENCES_SHARED)->value('value'), true);
        } catch (\Throwable) {
            return [];
        }
        if (!is_array($v)) return [];
        $out = [];
        foreach ($v as $co => $ids) {
            if (!is_string($co) || !is_array($ids)) continue;
            $out[$co] = array_values(array_unique(array_map('intval', array_filter($ids, fn ($i) => is_numeric($i) && (int) $i > 0))));
        }

        return $out;
    }

    /** @param array<string, list<int>> $shared */
    private static function putShared(array $shared): void
    {
        ksort($shared);
        DB::table('app_settings')->updateOrInsert(['key' => self::SEQUENCES_SHARED], ['value' => json_encode($shared), 'updated_at' => now()]);
    }

    /** @return list<array{id: int, name: string, companies: list<string>, owner: string}> */
    public static function tagMessages(bool $write = true): array
    {
        if (!Schema::hasTable('chatblast_messages') || !Schema::hasTable('chatblast_campaigns')) return [];
        $default = Company::default();
        $users = [];
        foreach (DB::table('chatblast_campaigns')->get(['step_messages', 'host_scope']) as $c) {
            $co = trim((string) $c->host_scope) === '' ? $default : (string) $c->host_scope;
            foreach ((array) json_decode((string) $c->step_messages, true) as $m) if (is_numeric($m)) $users[(int) $m][$co] = true;
        }
        $report = [];
        foreach (DB::table('chatblast_messages')->whereNull('host_scope')->orderBy('id')->get(['id', 'name']) as $m) {
            $cos = array_keys($users[(int) $m->id] ?? []);
            if ($cos === [] || $cos === [$default]) continue;
            $owner = count($cos) === 1 ? $cos[0] : $default;
            $report[] = ['id' => (int) $m->id, 'name' => (string) $m->name, 'companies' => $cos, 'owner' => $owner];
            if ($write && $owner !== $default) DB::table('chatblast_messages')->where('id', $m->id)->whereNull('host_scope')->update(['host_scope' => $owner]);
        }

        return $report;
    }

    /** @return list<array{id: int, handle: string, companies: list<string>, owner: string}> */
    public static function tagAgents(bool $write = true): array
    {
        if (!Schema::hasTable('br_agents') || !Schema::hasTable('br_meeting_agents')) return [];
        $default = Company::default();
        $users = [];
        foreach (DB::table('br_meeting_agents as ma')->join('br_meetings as m', 'm.id', '=', 'ma.meeting_id')->distinct()->get(['ma.agent_id', 'm.user_id']) as $r) {
            $users[(int) $r->agent_id][Company::ofUser((int) $r->user_id)] = true;
        }
        $report = [];
        foreach (DB::table('br_agents')->whereNull('host_scope')->orderBy('id')->get(['id', 'handle']) as $a) {
            $cos = array_keys($users[(int) $a->id] ?? []);
            if ($cos === [] || $cos === [$default]) continue;
            $owner = count($cos) === 1 ? $cos[0] : $default;
            $report[] = ['id' => (int) $a->id, 'handle' => (string) $a->handle, 'companies' => $cos, 'owner' => $owner];
            if ($write && $owner !== $default) DB::table('br_agents')->where('id', $a->id)->whereNull('host_scope')->update(['host_scope' => $owner]);
        }

        return $report;
    }

    /** @return list<array{id: int, name: string, owner: string}> */
    public static function tagGroups(bool $write = true): array
    {
        if (!Schema::hasTable('br_groups') || !Schema::hasTable('br_group_agents')) return [];
        $default = Company::default();
        $agentCo = [];
        foreach (DB::table('br_agents')->get(['id', 'host_scope']) as $a) $agentCo[(int) $a->id] = trim((string) $a->host_scope) === '' ? $default : (string) $a->host_scope;
        $report = [];
        foreach (DB::table('br_groups')->whereNull('host_scope')->orderBy('id')->get(['id', 'name']) as $g) {
            $cos = array_values(array_unique(array_map(fn ($id) => $agentCo[(int) $id] ?? $default,
                DB::table('br_group_agents')->where('group_id', $g->id)->pluck('agent_id')->all())));
            if (count($cos) !== 1 || $cos[0] === $default) continue;
            $report[] = ['id' => (int) $g->id, 'name' => (string) $g->name, 'owner' => $cos[0]];
            if ($write) DB::table('br_groups')->where('id', $g->id)->whereNull('host_scope')->update(['host_scope' => $cos[0]]);
        }

        return $report;
    }
}
