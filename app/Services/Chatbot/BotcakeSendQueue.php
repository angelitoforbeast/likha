<?php

namespace App\Services\Chatbot;

use App\Jobs\ResumeChatbotSend;
use App\Jobs\ResumeChatbotSequenceSend;
use App\Jobs\SendChatblastMessage;
use App\Models\BotcakeChat;
use App\Models\BotcakeMessage;
use App\Services\ChatblastSender;
use App\Services\PageSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Ang padala sa Botcake na hindi naghihintay: ang ticket (botcake_send_requests) na ipinapasa ng takbo ng chatbot (isang
 * send_content) o ng chatblast job (ang tatlong hakbang), kinukuha ng botcake:send-pool. Gaya ng ChatbotAiQueue, ang bawat
 * paglipat ng status ay kondisyonal (WHERE sa dating status at sa may hawak), kaya walang nadodoble:
 * chatbot: pending → sending → done | failed → resumed; chatblast: pending → sending → done.
 * Hindi na inuulit ang padalang natawag na (called_at, o ang send_flow sa steps ng chatblast) pagkatapos ng crash.
 */
class BotcakeSendQueue
{
    public const TABLE = 'botcake_send_requests';
    public const MARK = 'send:'; // ang __ai ng customer habang hinihintay ang resulta ng padala
    public const CHATBOT_SECONDS = 600; // gaya ng naghihintay na worker sa matagal na pila; ang chat na lampas 30 minuto ay hindi na sinasagot
    public const DEAD_POOL_SECONDS = 60; // ang "sending" ay ibinabalik lang kapag ganito na katagal walang heartbeat (hindi ang mabagal na pool)
    // Ang paghihintay sa pila ay walang bayad (ang lock ng customer ay kinukuha ng pool kapag sinimulan na ang mensahe), kaya
    // ang deadline ay para lang sa talagang naipit (hal. patay ang pool), hindi sa mahabang pila ng malaking chatblast.
    public const CHATBLAST_SECONDS = 3 * 3600;
    public const KEEP_DAYS = 2;
    public const REDISPATCH_SECONDS = 30;
    // Ang mga index na binabasa ng sweep (create migration).
    public const STATUS_PRIORITY_INDEX = 'botcake_send_requests_status_priority_id_index';
    public const CREATED_INDEX = 'botcake_send_requests_created_at_index';

    /** Ang table, binabasa sa $index (USE INDEX, kapag mayroon ang index). */
    private static function on(string $index): \Illuminate\Database\Query\Builder
    {
        return SweepLimit::useIndex(DB::table(self::TABLE), self::TABLE, $index);
    }

    /** Naka-on, may buhay na botcake:send-pool, at may table na. */
    public static function enabled(): bool
    {
        return (bool) config('services.botcake.async_sends', true) && BotcakeSendPool::alive() && Schema::hasTable(self::TABLE);
    }

    /**
     * Ipapasa ba ang padala ng takbong ito: live (hindi Test o sequence), at naka-on ang mga sagot. Spec 361: the page on a
     * gateway too: its HTTP call waited inside the chatbot-high worker (10–41 s on a send with no answer). The pool sends
     * each ticket by the page's provider when it takes it (Botcake, or the page's gateway, with the gateway failover to
     * Botcake in the page's Botcake lane), and the run goes on with the result, as for Botcake.
     */
    public static function async(FlowRun $run, Outbox $outbox): bool
    {
        return !$run->test && $run->startedBy === null && $outbox instanceof BotcakeOutbox && BotcakeOutbox::enabled() && self::enabled()
            // Spec 454: a meta page sends straight to Meta in the run (MetaProvider), not through the pool.
            && ChatbotProvider::name($run->pageName) !== ChatbotProvider::META;
    }

    public static function chatbotCustomer(int|string $pageId, int|string $psid): string
    {
        return 'chatbot:' . $pageId . ':' . $psid;
    }

    /**
     * Ang send_content ng isang node bilang ticket, at ang marka ng customer. Null kapag walang token ang page (ang
     * naghihintay na padala ang magtatala ng failed, gaya ng dati).
     */
    public static function submitChatbot(FlowRun $run, string $nodeId, array $messages): ?string
    {
        if (ChatbotProvider::name($run->pageName) === ChatbotProvider::BOTCAKE
            && trim((string) app(PageSettings::class)->get($run->pageName, 'botcake', 'token')) === '') return null;
        $id = (string) Str::uuid();
        $run->runId ??= bin2hex(random_bytes(4));
        DB::table(self::TABLE)->insert([
            'request_id' => $id, 'kind' => 'chatbot', 'priority' => 0, 'customer' => self::chatbotCustomer($run->pageId, $run->fields->psid),
            'page_id' => (int) $run->pageId, 'page_name' => $run->pageName, 'psid' => (string) $run->fields->psid, 'chat_id' => $run->chatId,
            'flow_id' => $run->flowId, 'node_id' => $nodeId, 'run_id' => $run->runId,
            'payload' => json_encode(['messages' => $messages] + ($run->tags ? ['tags' => $run->tags] : []), JSON_UNESCAPED_UNICODE),
            'context' => json_encode(['input' => $run->input, 'full_name' => $run->fullName, 'received_at' => $run->receivedAt,
                'ai_calls' => $run->aiCalls, 'steps' => $run->steps, 'ad_group' => $run->adGroup], JSON_UNESCAPED_UNICODE),
            'status' => 'pending', 'deadline_at' => now()->addSeconds(self::CHATBOT_SECONDS), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $run->fields->set(CustomerFields::AI, self::MARK . $id);

        return $id;
    }

    /**
     * Ang tatlong hakbang ng isang chatblast na mensahe bilang ticket. Walang lock habang naghihintay sa pila: ang pool ang
     * kukuha ng lock ng customer kapag sinimulan na ang mensahe (started), at ang ayos kada customer ay sa claim.
     */
    public static function submitChatblast(BotcakeMessage $m, array $cfg, string $lockKey): bool
    {
        if (!self::enabled()) return false;
        DB::table(self::TABLE)->insert([
            // Ang Delivering ay nauuna sa ibang chatblast (gaya ng chatblast-high sa Horizon).
            'request_id' => (string) Str::uuid(), 'kind' => 'chatblast', 'priority' => $m->kind === ChatblastSender::HIGH_KIND ? 1 : 2, 'customer' => $lockKey,
            'page_id' => (int) $cfg['page_id'], 'page_name' => $m->page_name, 'psid' => (string) $m->psid, 'message_id' => $m->id,
            'payload' => json_encode(['lock_key' => $lockKey]), // ang token at mga ID ay binabasa ng pool sa page settings
            'status' => 'pending', 'deadline_at' => now()->addSeconds(self::CHATBLAST_SECONDS), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return true;
    }

    /** Ang ticket na kasama ng resume job (mula sa row, gaya ng nabasa ng pool). */
    public static function ticket(object $row): array
    {
        return ['request_id' => (string) $row->request_id, 'page_id' => (int) $row->page_id, 'psid' => (int) $row->psid,
            'chat_id' => $row->chat_id === null ? null : (int) $row->chat_id, 'flow_id' => (int) $row->flow_id, 'node_id' => (string) $row->node_id];
    }

    /** May hawak pa bang ticket ang chatblast na mensahe (pending o sending)? */
    public static function holds(int $messageId): bool
    {
        return Schema::hasTable(self::TABLE) && DB::table(self::TABLE)->where('message_id', $messageId)->whereIn('status', ['pending', 'sending'])->exists();
    }

    /**
     * Kunin ang hanggang $n na pending, kondisyonal, para sa pool na $owner. Laging ang pinakaunang hindi pa tapos ng bawat
     * customer lang: ang kasunod ay naghihintay hanggang matapos ito (ayos ng padala kada customer). Ayon sa priority: ang
     * chatbot, saka ang Delivering, saka ang ibang chatblast. $accept (ng pool) ang nagpapasya kung may puwang pa ang page ng
     * row; ang tinanggihan ay naiiwang pending. $fullPages: puno na ang page para sa chatblast; $fullForReplies: puno na ang
     * page para sa sagot ng bot (priority 0), na may sariling puwesto kahit puno ng chatblast ang page. $repliesOnly: puno na
     * ng chatblast ang pool, kaya ang mga sagot lang ang hinahanap (hindi binabasa ang daan-daang chatblast kada ikot). $part:
     * ang bahagi ng mga page ng prosesong ito ng sequence pool ([N, k]: page_id % N = k; spec 301), null = lahat; spec 384:
     * also a reply share's pages. $replyParts (spec 384, botcake:send-pool): [N, [k, ...]], the bot replies (priority 0) of
     * the pages of those reply shares only (page_id % N in k...), the chatblast as before; null = every reply.
     * @return array<int, object>
     */
    public static function claim(string $owner, int $n, ?callable $accept = null, ?callable $then = null, array $fullPages = [], array $fullForReplies = [], bool $repliesOnly = false, bool $sequence = false, bool $blastsOnly = false, ?array $part = null, ?array $replyParts = null): array
    {
        if ($n <= 0) return [];
        $t = self::TABLE;
        $rows = self::candidates($n * 5, $fullPages, $fullForReplies, $repliesOnly, $sequence, $blastsOnly, $part, $replyParts);
        $out = [];
        foreach ($rows as $candidate) {
            if (count($out) >= $n) break;
            if ($accept && !$accept($candidate)) continue;
            $id = $candidate->id;
            $ok = DB::table($t)->where('id', $id)->where('status', 'pending')
                ->update(['status' => 'sending', 'claimed_by' => $owner, 'claimed_at' => now(), 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);
            if ($ok !== 1) continue;
            $row = DB::table($t)->where('id', $id)->first();
            if ($then) $then($row); // agad: ang susunod na $accept ay nakikita na ito
            $out[] = $row;
        }

        return $out;
    }

    /** Ilang basa ng kandidato ang claimSequence sa isang ikot (ang una, at kapag may page na napuno sa ikot na ito). */
    public const SEQUENCE_CLAIM_READS = 3;

    /**
     * Ang claim ng chatbot:sequence-pool (spec 305): ang parehong mga kandidato at ang parehong ayos kada customer gaya ng
     * claim(), pero ang mga tinanggap ay kinukuha sa iisang kondisyonal na UPDATE kada basa at binabasa sa iisang SELECT sa
     * dulo: ilang query kada ikot, hindi dalawa kada ticket (ang bawat query ay humaharang sa loop ng pool). $accept ang
     * nagpapasya sa bawat kandidato at ito rin ang nagbibilang ng mga tinanggap na nito sa ikot na ito (wala pang row). Ang
     * page ng kandidatong tinanggihan (puno na ang lane) ay hindi na isinasama sa susunod na basa ng ikot: kapag puno ang
     * listahan ng mahabang pila ng isang page na may isang puwang lang, ang ibang page ay nakikita pa rin sa parehong ikot.
     * @return array<int, object> ang mga nakuha, ayon sa id
     */
    public static function claimSequence(string $owner, int $n, callable $accept, array $fullPages = [], ?array $part = null): array
    {
        if ($n <= 0) return [];
        $ids = [];
        $skip = $fullPages;
        for ($read = 0; $read < self::SEQUENCE_CLAIM_READS && count($ids) < $n; $read++) {
            $limit = ($n - count($ids)) * 5;
            $rows = self::candidates($limit, $skip, [], false, true, false, $part);
            $take = [];
            $full = [];
            foreach ($rows as $candidate) {
                if (count($ids) + count($take) >= $n) break;
                if ($accept($candidate)) $take[] = $candidate->id;
                else $full[(string) $candidate->page_name] = true;
            }
            if ($take) {
                DB::table(self::TABLE)->whereIn('id', $take)->where('status', 'pending')
                    ->update(['status' => 'sending', 'claimed_by' => $owner, 'claimed_at' => now(), 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);
                $ids = array_merge($ids, $take);
            }
            // Isa pang basa lang kapag puno ang listahan (may iba pa sa likod) at may page na napuno sa basang ito.
            $full = array_diff(array_keys($full), $skip);
            if (count($rows) < $limit || !$full) break;
            $skip = array_merge($skip, $full);
        }
        if (!$ids) return [];

        // Ang nakuha talaga ng UPDATE (sending, ang may hawak ay ito): ang kandidatong naunahan ng iba ay wala rito.
        return DB::table(self::TABLE)->where('claimed_by', $owner)->where('status', 'sending')->whereIn('id', $ids)->orderBy('id')->get()->all();
    }

    /**
     * Ang mga kandidato ng claim: ang pinakaunang hindi pa tapos ng bawat customer lang, ayon sa priority at id, hanggang
     * $limit (ang paliwanag ng bawat filter ay sa claim()).
     */
    private static function candidates(int $limit, array $fullPages, array $fullForReplies, bool $repliesOnly, bool $sequence, bool $blastsOnly, ?array $part, ?array $replyParts = null): \Illuminate\Support\Collection
    {
        $t = self::TABLE;

        return DB::table("$t as t")->where('t.status', 'pending')->where(fn ($q) => $q->whereNull('t.next_at')->orWhere('t.next_at', '<=', now()))
            // Ang sequence ticket ay walang deadline na nagpapabigo: naghihintay hanggang sa pool (huli, hindi nawawala).
            ->where(fn ($q) => $sequence ? $q : $q->where('t.deadline_at', '>', now()))
            // Ang page na puno na ang lane ay hindi na isinasama sa SQL: hindi nito mapupuno ang listahan ng kandidato (ang ibang page ay nakikita pa rin).
            ->when($fullPages, fn ($q) => $q->where(fn ($w) => $w->where('t.priority', 0)->orWhereNotIn('t.page_name', $fullPages)))
            ->when($fullForReplies, fn ($q) => $q->where(fn ($w) => $w->where('t.priority', '>', 0)->orWhereNotIn('t.page_name', $fullForReplies)))
            ->when($repliesOnly, fn ($q) => $q->where('t.priority', 0))
            ->when($blastsOnly, fn ($q) => $q->where('t.priority', '>', 0)) // the replies are botcake:reply-pool's
            // Ang sequence ticket ay sa chatbot:sequence-pool lang; ang botcake:send-pool ay hindi kailanman kumukuha nito.
            ->where('t.priority', $sequence ? '=' : '<', self::SEQUENCE_PRIORITY)
            ->tap(fn ($q) => self::inPart($q, $part, 't.page_id'))
            ->when($replyParts !== null, fn ($q) => $q->where(fn ($w) => $w->where('t.priority', '>', 0)->orWhere(fn ($r) => self::inParts($r, $replyParts, 't.page_id'))))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from("$t as o")->whereColumn('o.customer', 't.customer')->whereColumn('o.id', '<', 't.id')
                ->whereIn('o.status', ['pending', 'sending']))
            ->orderBy('t.priority')->orderBy('t.id')->limit($limit)->get(['t.id', 't.request_id', 't.page_name', 't.kind', 't.priority']);
    }

    /** May hawak pa ba ang $owner sa ticket (sending)? Sinusuri bago ang bawat tawag sa Botcake. */
    public static function owns(object $row, string $owner): bool
    {
        return DB::table(self::TABLE)->where('id', $row->id)->where('status', 'sending')->where('claimed_by', $owner)->exists();
    }

    /**
     * Itatala bago tumawag sa Botcake (ang send_content ng chatbot, o ang send_flow ng chatblast): pagkatapos nito, hindi na
     * inuulit kahit mag-crash. false = hindi na hawak ng $owner (hal. kinuha ng bagong pool, o natawag na): walang tawag.
     */
    public static function called(object $row, string $owner, ?array $call = null): bool
    {
        // Spec 361: a gateway call keeps its via, client_ref and route (as calledSequence), so a crash after it is recorded on that gateway.
        return DB::table(self::TABLE)->where('id', $row->id)->where('status', 'sending')->where('claimed_by', $owner)->whereNull('called_at')
            ->update(['called_at' => now(), 'updated_at' => now()] + ($call !== null ? ['result' => json_encode($call)] : [])) === 1;
    }

    /**
     * Ang resulta ng send_content (sent o failed) ng ticket na hawak pa ng $owner: ang talaan (chatbot_replies), saka ang
     * resume. false = hindi na hawak (huli na o kinuha ng iba): walang ginagawa.
     * @param array{status: string, error: ?string, http: ?int} $o
     */
    public static function finishChatbot(object $row, ?string $owner, array $o): bool
    {
        // Walang may hawak (sweep): ang pending lang, para hindi maagaw ang kakukuha pa lang ng pool.
        $q = DB::table(self::TABLE)->where('id', $row->id);
        if ($owner !== null) $q->where('status', 'sending')->where('claimed_by', $owner);
        else $q->where('status', 'pending');
        // Ang marka ng hindi maabot ay bago bitawan ang ticket: ang susunod na padala sa customer ay makikita na ito.
        if ($o['status'] === 'failed') CustomerReach::note($row->page_id, $row->psid, $o['error'], $o['raw'] ?? null);
        // A send through the SEND IMAGE flow returns its messages with markers (ImageFlow::VIA): those are recorded.
        $sent = isset($o['messages']) ? (array) $o['messages'] : null;
        unset($o['messages']);
        // Spec 361: via, ref and route of a gateway ticket; recorded = the pool wrote the rows itself (the gateway's and the
        // failover's Botcake attempt), so the ticket carries the result the run goes on with.
        $via = (string) ($o['via'] ?? ChatbotProvider::BOTCAKE);
        $recorded = !empty($o['recorded']);
        $gateway = Gateways::valid($via);
        // A gateway ticket is never sent again by the flow (FlowEngine::retrySend reads "retry" as already retried): the
        // gateway send has its own connect retry with the same client_ref, and the failover its own Botcake retry.
        // Spec 454: a direct Meta send has its own tries (MetaProvider) and is never sent again by the flow either.
        $context = $gateway || $via === ChatbotProvider::META ? ['context' => json_encode(['retry' => 1] + (array) json_decode((string) ($row->context ?? ''), true), JSON_UNESCAPED_UNICODE)] : [];
        $ok = $q->update(['status' => $o['status'] === 'failed' ? 'failed' : 'done', 'result' => json_encode($o, JSON_UNESCAPED_UNICODE),
            'error' => $o['error'] === null ? null : mb_substr($o['error'], 0, 255), 'http' => $o['http'], 'done_at' => now(), 'updated_at' => now()] + $context);
        if ($ok !== 1) return false;
        $payload = (array) json_decode((string) $row->payload, true);
        if (!$recorded) {
            BotcakeOutbox::record((int) $row->page_id, (int) $row->psid, $row->chat_id === null ? null : (int) $row->chat_id, $row->flow_id === null ? null : (int) $row->flow_id,
                (string) $row->node_id, 'send', $sent ?? (array) ($payload['messages'] ?? []), $o['status'], $o['error'], $o['http'], $o['raw'] ?? null,
                is_array($payload['tags'] ?? null) ? $payload['tags'] : null, $via, $o['ref'] ?? null, $o['route'] ?? null);
        }
        // Spec 324: Botcake failing on a page that the watcher moved there for send failures (GatewayFailover::botcakeResult).
        if (!$gateway && GatewayFailover::on() && ($page = BotcakeChat::pageMap()[(string) $row->page_id] ?? null) !== null) {
            try {
                app(GatewayFailover::class)->botcakeResult($page, $o);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        ResumeChatbotSend::dispatch(self::ticket($row));

        return true;
    }

    /**
     * Tapos na ang chatblast na mensahe (ang status ay naisulat na ng stepper): bitawan ang lock at itakda ang gap. Kapag
     * hindi pa nakuha ang lock (natapos bago magsimula, hal. nagbago ang page settings), walang gap: walang naipadala.
     */
    public static function finishChatblast(object $row, ?string $owner): bool
    {
        $q = DB::table(self::TABLE)->where('id', $row->id);
        if ($owner !== null) $q->where('status', 'sending')->where('claimed_by', $owner);
        else $q->where('status', 'pending');
        if ($q->update(['status' => 'done', 'done_at' => now(), 'updated_at' => now()]) !== 1) return false;
        if ((string) $row->lock_owner !== '') app(ChatblastSender::class)->afterPool((string) $row->customer, (string) $row->lock_owner);

        return true;
    }

    /**
     * Sinimulan ng pool ang chatblast na hawak nito: ang lock ng customer ($lockOwner) ay itinatala sa ticket, para mabitawan
     * ng finishChatblast, recover o sweep. false = hindi na hawak ng $owner.
     */
    public static function started(object $row, string $owner, string $lockOwner): bool
    {
        if (DB::table(self::TABLE)->where('id', $row->id)->where('status', 'sending')->where('claimed_by', $owner)
            ->update(['lock_owner' => $lockOwner, 'updated_at' => now()]) !== 1) return false;
        $row->lock_owner = $lockOwner;

        return true;
    }

    /**
     * Hindi pa masisimulan ang chatblast (may hawak ng customer o nasa gap pa): balik sa pending, kukunin ulit pagkalipas ng
     * $seconds. Walang nabibigo at walang job na ibinabalik; ang kasunod ng customer ay naghihintay pa rin sa likod nito.
     */
    public static function later(object $row, string $owner, int $seconds): bool
    {
        return DB::table(self::TABLE)->where('id', $row->id)->where('status', 'sending')->where('claimed_by', $owner)
            ->update(['status' => 'pending', 'claimed_by' => null, 'next_at' => now()->addSeconds($seconds), 'updated_at' => now()]) === 1;
    }

    /**
     * Ang naiwang "sending" ng pool na namatay (hindi $owner):
     * - hindi pa natawag → pending (ipapadala nang isang beses ng bagong pool);
     * - chatbot, natawag na → failed na "Botcake did not answer" (gaya ng nawalang tawag), saka ang resume; hindi inuulit;
     * - chatblast → unknown kapag natawag na ang send_flow, kung hindi ay uulitin ang tatlong hakbang.
     * Spec 384: $owner may be a list (the live pools: none of theirs is taken); $part: a reply share's pages only;
     * $repliesOnly: the bot replies only (a reply share never takes back the chatblast).
     */
    public static function recover(string|array|null $owner, ?SweepLimit $limit = null, ?array $part = null, bool $repliesOnly = false): int
    {
        if (!Schema::hasTable(self::TABLE)) return 0;
        $n = 0;
        $q = DB::table(self::TABLE)->where('status', 'sending')->where('kind', '!=', self::SEQUENCE)
            ->when(is_string($owner) && $owner !== '', fn ($q) => $q->where(fn ($w) => $w->whereNull('claimed_by')->orWhere('claimed_by', '!=', $owner)))
            ->when(is_array($owner) && $owner, fn ($q) => $q->where(fn ($w) => $w->whereNull('claimed_by')->orWhereNotIn('claimed_by', $owner)))
            ->when($repliesOnly, fn ($q) => $q->where('kind', 'chatbot'))->tap(fn ($q) => self::inPart($q, $part));
        $rows = ($limit ? $limit->cap($q) : $q)->get(); // sa sweep: may hangganan ng oras
        foreach ($rows as $row) {
            $back = fn () => DB::table(self::TABLE)->where('id', $row->id)->where('status', 'sending')->where('claimed_by', $row->claimed_by)
                ->update(['status' => 'pending', 'claimed_by' => null, 'called_at' => null, 'updated_at' => now()]);
            if ($row->kind === 'chatblast') {
                if (app(ChatblastSender::class)->lost((int) $row->message_id, $row->called_at !== null)) {
                    // Naghihintay ulit sa pila: hindi hawak ang lock ng customer (kukunin ulit ng pool kapag sinimulan).
                    if ($back() === 1 && (string) $row->lock_owner !== '') {
                        Cache::restoreLock((string) $row->customer, (string) $row->lock_owner)->release();
                        DB::table(self::TABLE)->where('id', $row->id)->where('status', 'pending')->update(['lock_owner' => null]);
                    }
                } else {
                    self::finishChatblast($row, $row->claimed_by);
                }
            } elseif ($row->called_at === null) {
                $back();
            } else {
                // Spec 361: a gateway call (its via, client_ref and route from called()) is recorded on that gateway.
                $call = (array) json_decode((string) $row->result, true);
                $gw = Gateways::valid($call['via'] ?? null) ? ['via' => (string) $call['via'], 'ref' => $call['client_ref'] ?? null, 'route' => $call['route'] ?? null] : [];
                self::finishChatbot($row, $row->claimed_by, ['status' => 'failed', 'error' => self::noAnswer($gw['via'] ?? null), 'http' => null] + $gw);
            }
            $n++;
        }

        return $n;
    }

    /**
     * Ang pending na lampas na sa deadline (hindi naipadala ng pool sa oras): chatbot → failed (failed port); chatblast →
     * balik sa queue (ang job ang magpapadala ulit). Ang "sending" ng patay na pool kapag walang buhay na pool. Ang done o
     * failed na hindi pa naituloy → resume ulit. Ang luma → binubura.
     * @return array{failed: int, requeued: int, redispatched: int, pruned: int}
     */
    public static function sweep(): array
    {
        $out = ['failed' => 0, 'requeued' => 0, 'redispatched' => 0, 'pruned' => 0];
        if (!Schema::hasTable(self::TABLE)) return $out;
        // Bawat SELECT ay may hangganan ng oras (SweepLimit): ang mabagal na query ay humihinto at isang warning lang, kaya
        // hindi naharang ng sweep ang pool nang matagal at walang query na naiiwang tumatakbo sa server.
        (new SweepLimit('botcake send sweep'))->run(function (SweepLimit $limit) use (&$out) {
            self::sweepWithin($limit, $out);
        });

        return $out;
    }

    /** Ang mga hakbang ng sweep, ang bawat SELECT sa loob ng $limit. */
    private static function sweepWithin(SweepLimit $limit, array &$out): void
    {
        // Spec 384: with N reply pools, never what a live reply share holds (one reply pool: as before). Spec 387: the same with the auto scale on.
        if (!BotcakeSendPool::alive(self::DEAD_POOL_SECONDS)) self::recover(BotcakeReplyPool::scoped() ? BotcakeReplyPool::liveOwners(self::DEAD_POOL_SECONDS) : null, $limit);

        // Sa index (status, priority, id): ang pending na hindi sequence lang ang binabasa, hindi ang buong table.
        foreach ($limit->cap(self::on(self::STATUS_PRIORITY_INDEX)->where('status', 'pending')->where('priority', '<', self::SEQUENCE_PRIORITY)
            ->where('kind', '!=', self::SEQUENCE)->where('deadline_at', '<=', now())->orderBy('id')->limit(500))->get() as $row) {
            if ($row->kind === 'chatblast') {
                if (DB::table(self::TABLE)->where('id', $row->id)->where('status', 'pending')->update(['status' => 'failed', 'error' => 'Not sent in time; queued again', 'done_at' => now(), 'updated_at' => now()]) !== 1) continue;
                BotcakeMessage::whereKey($row->message_id)->where('status', 'sending')->update(['status' => 'queued']);
                // Walang naipadala: ang lock lang ang binibitawan (walang gap ng customer).
                Cache::restoreLock((string) $row->customer, (string) $row->lock_owner)->release();
                SendChatblastMessage::dispatch((int) $row->message_id);
                $out['requeued']++;
            } elseif (self::finishChatbot($row, null, ['status' => 'failed', 'error' => 'The send pool did not send it in time', 'http' => null])) {
                $out['failed']++;
            }
        }

        // Ang done/failed na hindi pa naituloy: kada status sa index (kind, status, updated_at), ang 500 na pinakaluma, kaya
        // hanggang 500 lang ang binabasa (ang "status in (...) order by id" ay maaaring basahin ang buong table sa PRIMARY).
        // Ang pinakamababang 500 na id ng mga iyon, ayon sa id, gaya ng dati.
        $cutoff = now()->subSeconds(self::REDISPATCH_SECONDS);
        $stuck = collect();
        foreach (['done', 'failed'] as $status) {
            $stuck = $stuck->concat($limit->cap(DB::table(self::TABLE)->where('kind', 'chatbot')->where('status', $status)->where('updated_at', '<=', $cutoff)
                ->orderBy('updated_at')->orderBy('id')->limit(500))->get());
        }
        foreach ($stuck->sortBy('id')->take(500) as $row) {
            DB::table(self::TABLE)->where('id', $row->id)->update(['updated_at' => now()]);
            ResumeChatbotSend::dispatch(self::ticket($row));
            $out['redispatched']++;
        }

        // Ang luma: ang mga id ay hinahanap sa index ng created_at (may hangganan ng oras), saka binubura ayon sa id at sa
        // parehong kondisyon; ang DELETE na naka-ayos sa id ay maaaring basahin ang buong table at walang MAX_EXECUTION_TIME.
        $old = now()->subDays(self::KEEP_DAYS);
        $rule = fn ($q) => $q->where('created_at', '<', $old)->where('kind', '!=', self::SEQUENCE)->whereIn('status', ['resumed', 'failed', 'done']);
        $ids = $limit->cap(self::on(self::CREATED_INDEX)->where($rule)->orderBy('created_at')->orderBy('id')->limit(5000), ['id'])->pluck('id');
        if ($ids->isNotEmpty()) $out['pruned'] = DB::table(self::TABLE)->whereIn('id', $ids->all())->where($rule)->delete();
    }

    // ---- Ang sequence step (chatbot:sequence-pool) ----

    public const SEQUENCE = 'sequence';
    public const SEQUENCE_PRIORITY = 3;
    public const SEQUENCE_SECONDS = 25 * 3600; // talaan lang: ang sequence ticket ay hindi nabibigo dahil huli (ang 24 oras ay sinusuri bago ang tawag)
    /**
     * Ang mga node na walang epekto kapag inulit ang step mula sa Start (allowlist; ang Set ay set o clear lang, at ang
     * Condition + Set field ay laging set lang).
     */
    public const REPEATABLE = ['start', 'condition', 'condition_set', 'send', 'end'];

    /** May table na (naka-memo sa app kapag mayroon na: tinatawag ito sa bawat step at padala). */
    public static function hasTable(): bool
    {
        $key = 'botcake-send-queue.table';
        if (app()->bound($key)) return true;
        if (!Schema::hasTable(self::TABLE)) return false;
        app()->instance($key, true);

        return true;
    }

    public static function sequenceCustomer(int|string $pageId, int|string $psid): string
    {
        return 'sequence:' . $pageId . ':' . $psid;
    }

    /**
     * Handa ba ang daan ng sequence: naka-on (services.chatbot.sequence_handoff), may column at table, buhay ang
     * chatbot:sequence-pool (may tanda nito sa beat), at ang botcake:send-pool ay patay o bago (iniiwan ang sequence; ang
     * luma ay kukunin ang ticket na parang chatblast).
     */
    public static function sequenceReady(): bool
    {
        return (bool) config('services.chatbot.sequence_handoff', true) && ChatbotSequences::hasInFlight() && self::hasTable()
            && SequenceSendPool::capable() && BotcakeSendPool::leavesSequences();
    }

    /** Ipapasa ba ang padala ng takbong ito: ang step ng sequence (live), naka-on ang mga sagot, at handa ang daan. Botcake at gateway, pareho. */
    public static function sequenceAsync(FlowRun $run, Outbox $outbox): bool
    {
        return !$run->test && $run->sequenceTicket !== null && $outbox instanceof BotcakeOutbox && BotcakeOutbox::enabled() && self::sequenceReady()
            && ChatbotProvider::name($run->pageName) !== ChatbotProvider::META; // spec 454: as async()
    }

    /** Walang epekto ang node kapag inulit: ang REPEATABLE, at ang Set na set o clear lang. */
    public static function repeatable(array $node): bool
    {
        $type = (string) ($node['type'] ?? '');
        if (in_array($type, self::REPEATABLE, true)) return true;

        return $type === 'set' && collect((array) ($node['config']['ops'] ?? []))->every(fn ($o) => in_array($o['op'] ?? 'set', ['set', 'clear'], true));
    }

    /** May epekto na ba ang takbo na hindi dapat ulitin (anumang node maliban sa REPEATABLE at sa Set na set/clear lang)? */
    public static function sideEffects(FlowRun $run): bool
    {
        if (!empty($run->sequenceTicket['side_effects'])) return true;
        $nodes = [];
        foreach ($run->graph['nodes'] ?? [] as $n) $nodes[$n['id']] = $n;
        foreach ($run->path as $p) {
            if (!self::repeatable($nodes[$p['node']] ?? ['type' => $p['type'] ?? ''])) return true;
        }

        return false;
    }

    /**
     * Ang padala ng step bilang ticket, at ang tali ng subscription dito, sa iisang transaksyon: ang tali ay kondisyonal
     * (active, parehong step, ang claim ng job o ang naunang ticket ng step), kaya hindi nakikita ng pool ang ticket na
     * walang tali. null = hindi na hawak ng takbo ang step (hal. sumagot ang customer): walang ticket, walang padala.
     */
    public static function submitSequence(FlowRun $run, string $nodeId, array $messages): ?string
    {
        $s = (array) $run->sequenceTicket;
        $id = (string) Str::uuid();
        $run->runId ??= bin2hex(random_bytes(4));
        $side = self::sideEffects($run);

        try {
            return self::link($run, $nodeId, $messages, $s, $id, $side);
        } catch (\Illuminate\Database\QueryException $e) {
            // Hal. deadlock sa paglipat ng page, kahit naulit: walang ticket; ang step ay ibinabalik sa tick (handOffFailed).
            report($e);
            $run->sequenceTicket = ['released' => true] + $s;

            return null;
        }
    }

    /** Ang ticket at ang tali, sa iisang transaksyon (hanggang 3 subok kapag deadlock). */
    private static function link(FlowRun $run, string $nodeId, array $messages, array $s, string $id, bool $side): ?string
    {
        return DB::transaction(function () use ($run, $nodeId, $messages, $s, $id, $side) {
            $stamp = now()->format('Y-m-d H:i:s');
            $prev = $s['request_id'] ?? null;
            $linked = DB::table('chatbot_sequence_subscriptions')->where('id', (int) $s['subscription_id'])->where('status', 'active')->where('current_step', (int) $s['current_step'])
                ->when(($s['stamp'] ?? null) !== null, fn ($q) => $q->where('dispatched_at', $s['stamp']))
                ->where(fn ($q) => $prev === null ? $q->whereNull('send_request_id') : $q->where('send_request_id', $prev))
                ->update(['send_request_id' => $id, 'dispatched_at' => $stamp, 'updated_at' => now()]);
            if ($linked !== 1) {
                $run->sequenceTicket = ['moved' => true] + $s;
                return null;
            }
            $sequence = array_intersect_key($s, array_flip(['subscription_id', 'current_step', 'step', 'due', 'name', 'sequence_id', 'first_sent_at']));
            DB::table(self::TABLE)->insert([
                'request_id' => $id, 'kind' => self::SEQUENCE, 'priority' => self::SEQUENCE_PRIORITY, 'customer' => self::sequenceCustomer($run->pageId, $run->fields->psid),
                'page_id' => (int) $run->pageId, 'page_name' => $run->pageName, 'psid' => (string) $run->fields->psid, 'chat_id' => null,
                'flow_id' => $run->flowId, 'node_id' => $nodeId, 'run_id' => $run->runId,
                'payload' => json_encode(['messages' => $messages] + ($run->tags ? ['tags' => $run->tags] : []), JSON_UNESCAPED_UNICODE),
                'context' => json_encode(['input' => $run->input, 'full_name' => $run->fullName, 'received_at' => $run->receivedAt, 'ai_calls' => $run->aiCalls,
                    'steps' => $run->steps, 'ad_group' => $run->adGroup, 'sequence' => $sequence, 'side_effects' => $side], JSON_UNESCAPED_UNICODE),
                'status' => 'pending', 'deadline_at' => now()->addSeconds(self::SEQUENCE_SECONDS), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $run->sequenceTicket = ['request_id' => $id, 'stamp' => $stamp, 'side_effects' => $side] + $s;

            return $id;
        }, 3);
    }

    /** May sequence ticket bang naghihintay na makuha ngayon (para sa galaw ng pool; $part: sa bahagi lang ng prosesong iyon)? */
    public static function sequencePending(?array $part = null): bool
    {
        return DB::table(self::TABLE)->where('status', 'pending')->where('priority', self::SEQUENCE_PRIORITY)
            ->where(fn ($q) => $q->whereNull('next_at')->orWhere('next_at', '<=', now()))->tap(fn ($q) => self::inPart($q, $part))->exists();
    }

    /**
     * Ang mga row ng mga page ng isang bahagi ng sequence pool ($part = [N, k]: page_id % N = k; spec 301). Mga integer
     * lang ang N at k (mula sa setting at sa --shard), kaya nakasulat sa SQL. null = walang hati (lahat ng page).
     */
    public static function inPart($q, ?array $part, string $column = 'page_id'): void
    {
        if ($part === null) return;
        [$n, $k] = [max(1, (int) $part[0]), (int) $part[1]];
        $q->whereRaw($q->getGrammar()->wrap($column) . ' % ' . $n . ' = ' . $k);
    }

    /** Spec 384: the rows of the pages of several shares ($parts = [N, [k, ...]]: page_id % N in k...), the rule of inPart. */
    public static function inParts($q, array $parts, string $column = 'page_id'): void
    {
        $n = max(1, (int) $parts[0]);
        $ks = implode(', ', array_map('intval', (array) $parts[1])) ?: '-1';
        $q->whereRaw($q->getGrammar()->wrap($column) . ' % ' . $n . ' in (' . $ks . ')');
    }

    /** May sagot ba ng bot sa customer na hindi pa tapos (pending o sending) sa botcake:send-pool? Ang sequence ay naghihintay dito. */
    public static function replyOpen(int|string $pageId, int|string $psid): bool
    {
        return DB::table(self::TABLE)->where('customer', self::chatbotCustomer($pageId, $psid))->whereIn('status', ['pending', 'sending'])->exists();
    }

    /** Ang called() ng sequence: itinatala rin ang daan, ang address (route, sa forbeast) at ang client_ref, para sa talaan kahit mamatay ang pool pagkatapos ng tawag. */
    public static function calledSequence(object $row, string $owner, string $via, string $ref, ?string $route = null): bool
    {
        // Kasama ang may hawak (active, ang ticket na ito): ang sagot ng customer na naisulat sa pagitan ay humihinto sa padala.
        return DB::table(self::TABLE)->where('id', $row->id)->where('status', 'sending')->where('claimed_by', $owner)->whereNull('called_at')
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('chatbot_sequence_subscriptions')->where('send_request_id', $row->request_id)->where('status', 'active'))
            ->update(['called_at' => now(), 'result' => json_encode(['via' => $via, 'client_ref' => $ref] + ($route !== null ? ['route' => $route] : [])), 'updated_at' => now()]) === 1;
    }

    /** Ang ticket na kasama ng resume job ng sequence. */
    public static function sequenceTicket(object $row): array
    {
        return ['request_id' => (string) $row->request_id];
    }

    /**
     * Ang resulta ng padala ng sequence ($o: status sent | failed | skipped, error, http, raw, via, ref, route, check) ng ticket na
     * hawak pa ng $owner (null = ang pending, para sa sweep): ang talaan (chatbot_replies, gaya ng padalang naghintay; ang
     * skipped ng pagsusuri bago ang tawag, "check", ay walang row), saka ang resume. false = hindi na hawak.
     */
    public static function finishSequence(object $row, ?string $owner, array $o): bool
    {
        $q = DB::table(self::TABLE)->where('id', $row->id);
        if ($owner !== null) $q->where('status', 'sending')->where('claimed_by', $owner);
        else $q->where('status', 'pending');
        $called = isset($o['via'], $o['ref']) ? [] : (array) json_decode((string) DB::table(self::TABLE)->where('id', $row->id)->value('result'), true);
        $o += ['via' => $called['via'] ?? ChatbotProvider::BOTCAKE, 'ref' => $called['client_ref'] ?? null, 'at' => now()->format('Y-m-d H:i:s')];
        if (!isset($o['route']) && isset($called['route'])) $o['route'] = $called['route'];
        // Gaya ng finishChatbot: ang marka bago bitawan ang ticket.
        if ($o['status'] === 'failed') CustomerReach::note($row->page_id, $row->psid, $o['error'], $o['raw'] ?? null);
        $sent = isset($o['messages']) ? (array) $o['messages'] : null; // as in finishChatbot: the marked messages of a send by flow
        unset($o['messages']);
        $ok = $q->update(['status' => $o['status'] === 'failed' ? 'failed' : 'done', 'result' => json_encode($o, JSON_UNESCAPED_UNICODE),
            'error' => $o['error'] === null ? null : mb_substr($o['error'], 0, 255), 'http' => $o['http'], 'done_at' => now(), 'updated_at' => now()]);
        if ($ok !== 1) return false;
        if (!isset($o['check'])) {
            $payload = (array) json_decode((string) $row->payload, true);
            $reply = BotcakeOutbox::recordRow((int) $row->page_id, (int) $row->psid, null, $row->flow_id === null ? null : (int) $row->flow_id, (string) $row->node_id, 'send',
                $sent ?? (array) ($payload['messages'] ?? []), $o['status'], $o['error'], $o['http'], $o['raw'] ?? null, is_array($payload['tags'] ?? null) ? $payload['tags'] : null,
                $o['via'], $o['ref'], $o['route'] ?? null);
            if ($o['status'] === 'failed' && Gateways::valid($o['via'])) self::failover($reply, $o);
        }
        ResumeChatbotSequenceSend::dispatch(self::sequenceTicket($row));

        return true;
    }

    /**
     * Spec 353: a step that the gateway refused or did not answer goes once to Botcake, like a reply (GatewayFailover; queued,
     * so the pool never waits on Botcake). A failure after the 202 comes by its send_status (SendStatus). The step itself goes
     * on as after any send, so the sequence never sends it again.
     */
    private static function failover(\App\Models\ChatbotReply $reply, array $o): void
    {
        if (!GatewayFailover::on()) return;
        try {
            $http = (int) ($o['http'] ?? 0);
            $body = is_string($o['raw'] ?? null) ? json_decode($o['raw'], true) : null;
            [$code, $sub] = ForbeastWatch::metaCode($body);
            app(GatewayFailover::class)->afterFailure($reply, GatewayFailover::failureOf($code, $sub, (string) $o['error'], $http, $body, null, $http !== 0));
        } catch (\Throwable $e) {
            report($e); // the fallback never stops the step
        }
    }

    /** Ang error ng tawag na walang sagot, ayon sa daan. */
    public static function noAnswer(?string $via): string
    {
        return (ChatbotProvider::isGateway($via) ? 'Gateway' : 'Botcake') . ' did not answer (HTTP 0)';
    }

    /**
     * Ang naiwang "sending" ng sequence pool na namatay (hindi ang $owner: isa, o ang listahan ng mga buhay): hindi pa natawag
     * → pending (isang beses ng bagong pool); natawag na → failed na walang sagot, saka ang resume. Hindi kailanman inuulit.
     * $part: ang mga page lang ng bahaging iyon ng pool.
     */
    public static function recoverSequence(string|array|null $owner, ?array $part = null): int
    {
        if (!Schema::hasTable(self::TABLE)) return 0;
        $n = 0;
        $rows = DB::table(self::TABLE)->where('status', 'sending')->where('kind', self::SEQUENCE)
            ->when($owner, fn ($q) => $q->where(fn ($w) => $w->whereNull('claimed_by')->orWhereNotIn('claimed_by', (array) $owner)))->tap(fn ($q) => self::inPart($q, $part))->get();
        foreach ($rows as $row) {
            if ($row->called_at === null) {
                DB::table(self::TABLE)->where('id', $row->id)->where('status', 'sending')->where('claimed_by', $row->claimed_by)->whereNull('called_at')
                    ->update(['status' => 'pending', 'claimed_by' => null, 'updated_at' => now()]);
            } else {
                $via = json_decode((string) $row->result, true)['via'] ?? null;
                self::finishSequence($row, $row->claimed_by, ['status' => 'failed', 'error' => self::noAnswer($via), 'http' => null]);
            }
            $n++;
        }

        return $n;
    }

    /**
     * Ang paglilinis ng mga sequence ticket (ang pool kada 5 s, ang chatbot:sequence-tick kada minuto). Ang pending ay hindi
     * kailanman binibigo dahil huli (huli ay puwede, nawala ay hindi); ang done o failed na hindi pa naituloy → resume ulit (unique ang job,
     * kaya hindi nagpapatong); ang luma → binubura nang paunti-unti.
     * @return array{failed: int, redispatched: int, pruned: int}
     */
    public static function sweepSequence(): array
    {
        $out = ['failed' => 0, 'redispatched' => 0, 'pruned' => 0];
        if (!Schema::hasTable(self::TABLE)) return $out;
        // Gaya ng sweep(): bawat SELECT ay may hangganan ng oras.
        (new SweepLimit('sequence send sweep'))->run(function (SweepLimit $limit) use (&$out) {
            self::sweepSequenceWithin($limit, $out);
        });

        return $out;
    }

    private static function sweepSequenceWithin(SweepLimit $limit, array &$out): void
    {
        // Kada status, sa index (status, priority, id), na naka-ayos na sa id: hindi binabasa ang buong table.
        foreach (['done', 'failed'] as $status) {
            foreach ($limit->cap(self::on(self::STATUS_PRIORITY_INDEX)->where('status', $status)->where('priority', self::SEQUENCE_PRIORITY)->where('updated_at', '<=', now()->subSeconds(self::REDISPATCH_SECONDS))
                ->orderBy('id')->limit(500))->get() as $row) {
                DB::table(self::TABLE)->where('id', $row->id)->update(['updated_at' => now()]);
                ResumeChatbotSequenceSend::dispatch(self::sequenceTicket($row));
                $out['redispatched']++;
            }
        }
        // Ang luma (tapos, pumalya, skipped o kinansela = resumed) ay binubura nang paunti-unti, isang beses kada minuto: hanggang sa
        // pinakabagong id na lampas KEEP_DAYS (isang basa sa index ng created_at), saka kada status sa index (status, priority, id).
        if (Cache::add('sequence-prune:' . ChatbotSequences::site(), 1, 60)) {
            $cutoff = $limit->cap(self::on(self::CREATED_INDEX)->where('created_at', '<', now()->subDays(self::KEEP_DAYS))->orderByDesc('created_at')->orderByDesc('id'), ['id'])->value('id');
            foreach ($cutoff === null ? [] : ['resumed', 'failed', 'done'] as $status) {
                $ids = $limit->cap(self::on(self::STATUS_PRIORITY_INDEX)->where('status', $status)->where('priority', self::SEQUENCE_PRIORITY)->where('id', '<=', $cutoff)
                    ->orderBy('id')->limit(5000), ['id'])->pluck('id');
                if ($ids->isNotEmpty()) $out['pruned'] += DB::table(self::TABLE)->whereIn('id', $ids->all())->delete();
            }
        }
    }
}
