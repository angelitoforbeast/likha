<?php

namespace App\Services\Chatbot;

use App\Models\BotcakeChat;
use App\Models\ChatbotReply;
use App\Services\OrderEncode\EncodeWait;
use App\Services\OrderEncode\FlowEncode;
use App\Services\OrderEncode\FlowHook;
use App\Services\OrderEncode\Upload;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ang takbo ng isang flow para sa isang chat. Kapag naghihintay ang customer sa "wait for reply" ng parehong flow,
 * doon nagpapatuloy (ang sagot ay sine-save sa field, saka ang port na reply); kung hindi, mula sa Start. Hanggang
 * 100 node kada takbo. Ang node na pumalya ay sumusunod sa port na failed kapag mayroon, kung hindi ay humihinto ang
 * takbo (itinatala); ang pumalyang padala ng send node ay hindi humihinto (afterSend). Ang mga padala at sheet row ay
 * dumadaan sa Outbox (live o Test).
 */
class FlowEngine
{
    public const MAX_STEPS = 100;
    public const MAX_AI_CALLS = 10;

    public function __construct(private ChatbotAi $ai)
    {
    }

    public function run(FlowRun $run, Outbox $outbox): FlowRun
    {
        try {
            return $this->steps($run, $outbox);
        } catch (Throwable $e) {
            // Pumalya sa labas ng isang hakbang (hal. database): ang `run` event ay naitatala pa rin, may dahilan.
            $run->ended('failed: ' . class_basename($e));
            throw $e;
        }
    }

    private function steps(FlowRun $run, Outbox $outbox): FlowRun
    {
        $nodes = [];
        foreach ($run->graph['nodes'] ?? [] as $n) $nodes[$n['id']] = $n;
        $edges = [];
        foreach ($run->graph['edges'] ?? [] as $e) $edges[$e['from'] . ':' . $e['port']] = $e['to'];

        // Itinuloy pagkatapos ng AI: sa AI node mismo (gamit ang sagot). Ang step ng sequence ay laging mula sa Start: hindi
        // nito ipinagpapatuloy o binubura ang wait ng main flow.
        if ($run->aiAnswer !== null || $run->sendResult !== null) {
            $current = ($run->aiAnswer ?? $run->sendResult)['node'];
            $run->started($run->aiAnswer !== null ? (!empty($run->aiAnswer['encode']) ? 'resumed after the encode' : 'resumed after AI') : 'resumed after send');
        } else {
            $current = $run->startedBy !== null ? false : $this->resumePoint($run, $nodes, $edges);
        }
        if ($current === false) {
            $start = collect($nodes)->firstWhere('type', 'start');
            $current = $start['id'] ?? null;
            $run->started($run->startedBy ?? 'new');
        }
        $suspended = false;
        $lastType = null;

        for ($steps = $run->steps; $current !== null; $steps++) {
            $run->steps = $steps;
            if ($steps >= self::MAX_STEPS) {
                $run->stopped = 'Stopped after ' . self::MAX_STEPS . ' steps (a loop in the flow?).';
                Log::warning('chatbot: step limit', ['flow' => $run->flowId, 'page' => $run->pageName, 'chat' => $run->chatId]);
                break;
            }
            $node = $nodes[$current] ?? null;
            if ($node === null) break;

            try {
                $r = $this->execute($node, $run, $outbox);
            } catch (Throwable $e) {
                report($e);
                $r = ['port' => 'failed', 'note' => 'Error: ' . mb_substr($e->getMessage(), 0, 200)];
            }

            $ports = FlowGraph::ports($node);
            $port = $r['port'] ?? null;
            $lastType = $node['type'];
            if ($node['type'] === 'condition') $run->event('condition', $node['id'], ['result' => $port === 'no' ? 'no' : str_replace('row_', 'row ', (string) $port)]);
            if ($port === 'failed' && !in_array('failed', $ports, true)) {
                // Walang failed port ang node na ito: hihinto ang takbo.
                $run->path[] = ['node' => $node['id'], 'type' => $node['type'], 'port' => null, 'note' => $r['note'] ?? null];
                $run->stopped = $r['note'] ?? 'The step failed.';
                Log::warning('chatbot: step failed', ['flow' => $run->flowId, 'page' => $run->pageName, 'chat' => $run->chatId, 'node' => $node['id'], 'note' => $run->stopped]);
                break;
            }
            $run->path[] = ['node' => $node['id'], 'type' => $node['type'], 'port' => $port, 'note' => $r['note'] ?? null];
            // "Counts as an order": dumaan ang takbo sa node (hindi pumalya, hindi pa naghihintay ng padala sa pool).
            if (!empty($node['config']['counts_order']) && $port !== 'failed' && empty($r['stop']) && empty($r['no_order']) && !$run->sendPending) {
                try {
                    ChatbotTags::order($run, $node['id']);
                } catch (Throwable $e) {
                    report($e); // ang talaan ng order ay hindi pumipigil sa takbo
                }
            }
            if (!empty($r['stop'])) {
                $run->stopped = $r['note'] ?? 'Stopped.';
                Log::warning('chatbot: run stopped', ['flow' => $run->flowId, 'page' => $run->pageName, 'chat' => $run->chatId, 'node' => $node['id'], 'note' => $run->stopped]);
                break;
            }
            if (!empty($r['suspend'])) $suspended = true;
            if (!empty($r['suspend']) || $port === null) break;

            $current = $edges[$node['id'] . ':' . $port] ?? null;
        }

        // Ang dahilan: ang huminto, ang naghihintay, ang End, ang pumalyang step na walang kasunod, o walang kasunod.
        $lastStep = $run->path ? end($run->path) : null;
        $reason = $run->stopped ?? ($suspended ? ($run->aiPending ? ($run->encodeWait !== null ? 'waiting for the encode' : 'waiting for the AI answer') : ($run->sendPending ? 'sending' : 'waiting for a reply')) : ($lastType === 'end' ? 'end'
            : (($lastStep['port'] ?? null) === 'failed' ? (string) ($lastStep['note'] ?? 'a step failed') : 'no next step')));
        $run->ended($reason);

        return $run;
    }

    /**
     * Ang susunod na node kapag nagpapatuloy mula sa "wait for reply" (null = walang kasunod, tapos na), o false kapag
     * walang hinihintay sa flow na ito (mula sa Start). Ang hinihintay sa ibang flow o sa nawalang node ay binubura.
     */
    private function resumePoint(FlowRun $run, array $nodes, array $edges): string|null|false
    {
        $wait = (string) $run->fields->get(CustomerFields::WAIT);
        if ($wait === '') return false;
        [$flowId, $nodeId] = array_pad(explode(':', $wait, 2), 2, '');
        $node = $nodes[$nodeId] ?? null;
        $unsent = $run->fields->get(CustomerFields::WAIT_UNSENT) === $wait;
        $run->fields->clear(CustomerFields::WAIT);
        if ((int) $flowId !== $run->flowId || !$node || $node['type'] !== 'send' || empty($node['config']['wait'])) return false;
        // Hindi naihatid ang tanong: hindi ito ang sagot (walang save, walang reply port); itatanong ulit at maghihintay.
        if ($unsent && $run->skippedAfter === null) {
            $run->started('question not delivered; asking again');

            return $nodeId;
        }

        if ($run->skippedAfter !== null) {
            // Walang sagot sa takdang oras: ang port na skipped, walang sine-save.
            $label = $run->skippedAfter;
            $run->started('no reply in ' . $label);
            $run->event('wait_skipped', $nodeId, ['after' => $label]);
            $run->path[] = ['node' => $nodeId, 'type' => 'send', 'port' => 'skipped', 'note' => 'No reply in ' . $label];

            return $edges[$nodeId . ':skipped'] ?? null;
        }

        $run->started('resumed after wait');
        if (($node['config']['save_to'] ?? '') !== '') {
            $run->fields->set($node['config']['save_to'], $run->input);
            $run->event('field', $nodeId, ['op' => 'set', 'field' => $node['config']['save_to'], 'value' => $run->input]);
        }
        // Ang tap na tugma sa payload ng isang button o quick reply ng step (ang una sa ayos ng mga port) at may wire ang exit
        // nito: doon. Ang iba (isinulat, hindi kilalang payload, walang wire) ay sa reply.
        if ($run->tap !== null) {
            foreach (FlowGraph::tapPorts((array) ($node['config']['items'] ?? [])) as $port => $t) {
                if (FlowGraph::tapPayload((string) ($t['payload'] ?? '')) !== $run->tap) continue;
                if (!isset($edges[$nodeId . ':' . $port])) break;
                $run->path[] = ['node' => $nodeId, 'type' => 'send', 'port' => $port, 'note' => 'Tapped "' . (string) ($t['title'] ?? '') . '"'];

                return $edges[$nodeId . ':' . $port];
            }
        }
        $run->path[] = ['node' => $nodeId, 'type' => 'send', 'port' => 'reply', 'note' => 'Reply received'];

        return $edges[$nodeId . ':reply'] ?? null;
    }

    /** @return array{port: ?string, note?: ?string, suspend?: bool} */
    private function execute(array $node, FlowRun $run, Outbox $outbox): array
    {
        $c = (array) ($node['config'] ?? []);

        return match ($node['type']) {
            'start' => ['port' => 'next'],
            'end' => ['port' => null],
            'condition' => $this->condition($c, $run),
            'condition_set' => $this->conditionSet($node, $c, $run),
            'send' => $this->send($node, $c, $run, $outbox),
            'set' => $this->set($node, $c, $run),
            'ai' => $this->ai($node, $c, $run, $outbox),
            'clear_ai' => $this->clearAi($node, $c, $run),
            'sheet' => $this->sheet($node, $c, $run, $outbox),
            'encode_order' => $this->encodeOrder($node, $c, $run, $outbox),
            'upload_macro' => $this->uploadMacro($node, $c, $run),
            'encode_macro' => $this->encodeMacro($node, $c, $run),
            'sequence' => $this->sequence($node, $c, $run),
            // Spec 321: ipinapadala ang order row ng takbo sa isang webhook (TeleSMS o naka-save na destination).
            'webhook' => app(FlowWebhook::class)->run($run, $node['id'], $c),
            // Spec 355: Get row, Insert row, Update row and Upsert on a saved source (sheet, our table or API).
            'get_row', 'insert_row', 'update_row', 'upsert_row' => app(TableStep::class)->run($run, $node['id'], $node['type'], $c),
            // Amendment 412-3: the booking steps, on the site's own booking tables.
            'booking_open_times', 'booking_book', 'booking_change', 'booking_fields' => app(\App\Services\Bookings\BookingSteps::class)->run($run, $node['id'], $node['type'], $c),
            default => ['port' => null],
        };
    }

    /** Subscribe o unsubscribe sa isang sequence (o sa lahat). Ang Test tab ay walang binabago. */
    private function sequence(array $node, array $c, FlowRun $run): array
    {
        $action = ($c['action'] ?? '') === 'unsubscribe' ? 'unsubscribe' : 'subscribe';
        $id = (int) ($c['sequence_id'] ?? 0);
        if ($run->test) {
            $name = $id ? (string) (\App\Models\ChatbotSequence::whereKey($id)->value('name') ?? '#' . $id) : 'all sequences';
            $run->event('sequence', $node['id'], ['op' => 'test', 'action' => $action, 'name' => $name]);
            return ['port' => 'next', 'note' => 'Test: would ' . $action . ' ' . $name];
        }
        // app(): ChatbotSequences ay gumagamit din ng engine na ito.
        $sequences = app(ChatbotSequences::class);
        $pageId = (int) $run->pageId;
        $psid = $run->fields->psid;
        if ($action === 'unsubscribe') {
            $names = $sequences->unsubscribe($id ?: null, $pageId, $psid, 'flow', $run, $node['id']);
            return ['port' => 'next', 'note' => $names ? 'Unsubscribed from ' . implode(', ', $names) : 'Not in any matching sequence'];
        }
        $r = $sequences->subscribe($id, $pageId, $psid, 'flow', $run->flowId, $run, $node['id']);

        return ['port' => 'next', 'note' => ucfirst($r['result']) . ': ' . $r['name']];
    }

    private function condition(array $c, FlowRun $run): array
    {
        $hit = $this->firstMatch($c, $run);

        return $hit === null ? ['port' => 'no', 'note' => 'No row matched'] : ['port' => 'row_' . $hit['number'], 'note' => $hit['note']];
    }

    /**
     * Condition + Set field: ang unang tugmang row ang sinusunod. Sariling exit (exit_<id>), o itinatakda ang field at lumalabas
     * sa iisang "set" ng lahat ng Set field na row. Ang condition event ay bago ang field event, gaya ng dalawang box.
     */
    private function conditionSet(array $node, array $c, FlowRun $run): array
    {
        $hit = $this->firstMatch($c, $run);
        $run->event('condition', $node['id'], ['result' => $hit === null ? 'no' : 'row ' . $hit['number']]);
        if ($hit === null) return ['port' => 'no', 'note' => 'No row matched'];
        $row = $hit['row'];
        if (($row['then'] ?? 'set') === 'exit') return ['port' => 'exit_' . ($row['id'] ?? ''), 'note' => $hit['note']];
        $field = (string) ($row['field'] ?? '');

        return ['port' => 'set', 'note' => $hit['note'] . '; ' . ($field === '' ? 'no field name, nothing set' : $this->setField($node, $field, (string) ($row['text'] ?? ''), $run))];
    }

    /** @return array{number: int, row: array, note: string}|null ang unang tugmang row (bilang mula 1), o null kapag wala */
    private function firstMatch(array $c, FlowRun $run): ?array
    {
        $vars = $run->vars();
        foreach (array_values((array) ($c['rows'] ?? [])) as $i => $row) {
            $name = ChatbotVars::norm(trim((string) ($row['variable'] ?? ''), "{} \t"));
            $subject = trim((string) ($vars[$name] ?? ''));
            $target = trim($run->text((string) ($row['value'] ?? '')));
            if (self::matches((string) ($row['rule'] ?? 'is'), $subject, $target)) {
                return ['number' => $i + 1, 'row' => $row, 'note' => "Row " . ($i + 1) . ": {$name} " . (FlowGraph::RULES[$row['rule']] ?? $row['rule'])];
            }
        }

        return null;
    }

    /** Ang mga patakaran ng Condition; hindi case-sensitive ang text. */
    public static function matches(string $rule, string $subject, string $target): bool
    {
        $s = mb_strtolower($subject);
        $t = mb_strtolower($target);
        $num = fn (string $v) => preg_replace('/[^\d.\-]/', '', $v);

        return match ($rule) {
            'is' => $s === $t,
            'is_not' => $s !== $t,
            'contains' => $t !== '' && str_contains($s, $t),
            'contains_any' => collect(preg_split('/[\r\n,]+/', $t))->map(fn ($v) => trim($v))->filter(fn ($v) => $v !== '')
                ->contains(fn ($v) => str_contains($s, $v)),
            'not_contains' => $t === '' || !str_contains($s, $t),
            'starts_with' => $t !== '' && str_starts_with($s, $t),
            'regex' => $target !== '' && @preg_match('~' . str_replace('~', '\~', $target) . '~iu', $subject) === 1,
            // Iisang valid na PH mobile sa variable (OrderPhone), hindi ang presyo o maikling numero.
            'has_phone' => \App\Services\OrderPhone::extract($subject) !== '',
            'is_empty' => $subject === '',
            'is_not_empty' => $subject !== '',
            'gt' => is_numeric($num($subject)) && is_numeric($num($target)) && (float) $num($subject) > (float) $num($target),
            'lt' => is_numeric($num($subject)) && is_numeric($num($target)) && (float) $num($subject) < (float) $num($target),
            default => false,
        };
    }

    private function send(array $node, array $c, FlowRun $run, Outbox $outbox): array
    {
        // Itinuloy pagkatapos ng padala (botcake:send-pool): ang resulta ang ginagamit, hindi na binubuo o ipinapadala ulit.
        if ($run->sendResult !== null && $run->sendResult['node'] === $node['id']) {
            $res = $this->takeSendResult($run);
            return $this->retrySend($node['id'], $run, $outbox, $res) ?? $this->afterSend($node, $c, $run, $res);
        }
        $messages = [];
        $templates = [];
        foreach ((array) ($c['items'] ?? []) as $item) {
            $v = trim($run->text((string) ($item['value'] ?? '')));
            if ($v === '') continue;
            // Ang alaala ng AI: ang sariling sagot lang nito (ai_text) sa mensaheng may AI variable; ang ibang mensahe ay nakatago
            // maliban kung "Show this message to the AI" (ai: true). Hindi ito ipinapadala sa Botcake/Forbeast (BotcakeOutbox::wire).
            $aiText = ($item['ai'] ?? null) === false ? null : $this->aiText($run, (string) ($item['value'] ?? ''));
            $mark = $aiText !== null ? ['ai_text' => $aiText] : ['ai' => ($item['ai'] ?? null) === true];
            $taps = $this->taps($run, $item);
            if (($item['type'] ?? 'text') === 'image') {
                if (!self::isUrl($v)) continue;
                $messages[] = ['type' => 'image', 'url' => $v] + array_diff_key($taps, ['buttons' => 1]) + $mark;
            } else {
                // Ang text na may button ay hanggang 640 sa Messenger: ang lumampas dahil sa variable ay pinuputol, hindi tinatanggihan.
                $max = isset($taps['buttons']) ? FlowGraph::MAX_BUTTON_TEXT : 2000;
                $messages[] = ['type' => 'text', 'text' => mb_substr($v, 0, $max)] + (mb_strlen($v) > $max && isset($taps['buttons']) ? ['text_cut' => true] : []) + $taps + $mark;
            }
            $templates[] = (string) ($item['value'] ?? '');
        }
        // Ang quick reply ay sa huling mensahe lang ipinapakita ng Messenger.
        foreach (array_keys(array_slice($messages, 0, -1, true)) as $k) unset($messages[$k]['quick_replies']);

        if (!$messages) return $this->afterSend($node, $c, $run, null);
        if ($stop = $this->mismatch($run, $node['id'])) return $stop;
        $run->tags = ChatbotTags::forSend($run, $templates);
        // Spec 324: the probe reply of a page moved to Botcake for send failures goes through the gateway in this run (the
        // outbox), not the Botcake pool.
        $async = BotcakeSendQueue::async($run, $outbox);
        if ($async && $run->chatId !== null && GatewayFailover::on()) $run->probe = app(GatewayFailover::class)->probeGateway($run->pageName);
        // Hindi hinihintay ang Botcake: ang padala ay sa botcake:send-pool, at humihinto ang takbo hanggang sa resulta.
        if ($async && $run->probe === null && BotcakeSendQueue::submitChatbot($run, $node['id'], $messages) !== null) {
            $run->sendPending = true;
            return ['port' => null, 'suspend' => true, 'note' => 'Sending ' . count($messages) . ' message' . (count($messages) === 1 ? '' : 's')];
        }
        // Ang step ng sequence: ang padala ay sa chatbot:sequence-pool (Botcake o gateway), at umuusad ang step sa resulta.
        if (BotcakeSendQueue::sequenceAsync($run, $outbox)) return $this->handOffSequence($run, $node['id'], $messages);
        // Ang step na naghihintay sa padala: itinatala sa row bago mismo ang HTTP request (SequenceAttempt), kaya ang job na namatay
        // sa gitna ng tawag ay hindi na inuulit, at ang namatay bago ang tawag ay hindi itinuturing na nagpadala.
        $res = SequenceAttempt::around($run->sequenceTicket !== null ? fn () => ChatbotSequences::markSending($run) : null, fn () => $outbox->send($run, $node['id'], $messages));

        return $this->afterSend($node, $c, $run, ['messages' => $messages, 'status' => $res['status'], 'error' => $res['error']]);
    }

    /**
     * Ang mga button at quick reply ng isang item, may laman na ang mga variable ng title: laging tatanggapin ng Messenger
     * (ang title na lampas 20 ay pinuputol at may marka na cut; tinatanggal ang walang title, ang title o payload na
     * naulit, at ang link na hindi https). Ang payload ay gaya ng naka-save. [] kapag wala.
     */
    private function taps(FlowRun $run, array $item): array
    {
        $out = [];
        foreach (['buttons', 'quick_replies'] as $key) {
            $titles = [];
            $payloads = [];
            $list = [];
            foreach ((array) ($item[$key] ?? []) as $t) {
                if (!is_array($t)) continue;
                $title = trim($run->text((string) ($t['title'] ?? '')));
                $cut = mb_strlen($title) > FlowGraph::MAX_TITLE;
                if ($cut) $title = rtrim(mb_substr($title, 0, FlowGraph::MAX_TITLE));
                $link = ($t['type'] ?? '') === 'web_url';
                $payload = $link ? null : (string) ($t['payload'] ?? '');
                if ($title === '' || isset($titles[mb_strtolower($title)]) || ($link ? !FlowGraph::httpsUrl((string) ($t['url'] ?? '')) : ($payload === '' || isset($payloads[$payload])))) continue;
                $titles[mb_strtolower($title)] = true;
                if (!$link) $payloads[$payload] = true;
                $list[] = ['title' => $title] + ($key === 'buttons' ? ['type' => $link ? 'web_url' : 'postback'] : [])
                    + ($link ? ['url' => (string) $t['url']] : ['payload' => $payload]) + ($cut ? ['cut' => true] : []);
            }
            if ($list) $out[$key] = $list;
        }

        return $out;
    }

    /**
     * Ipinapasa ang padala ng sequence step: humihinto ang takbo hanggang sa resulta. Kapag hindi na hawak ng takbo ang step
     * (hal. sumagot ang customer habang tumatakbo), walang ticket at walang padala: hihinto ang takbo.
     */
    private function handOffSequence(FlowRun $run, string $nodeId, array $messages): array
    {
        if (BotcakeSendQueue::submitSequence($run, $nodeId, $messages) === null) {
            return ['port' => null, 'stop' => true, 'note' => 'Stopped: the sequence step moved on before the send (nothing sent).'];
        }
        $run->sendPending = true;

        return ['port' => null, 'suspend' => true, 'note' => 'Sending ' . count($messages) . ' message' . (count($messages) === 1 ? '' : 's')];
    }

    /**
     * Ang sariling sagot ng AI sa isang template: ang value ng mga AI-output variable (save_to ng mga AI step ng flow) sa
     * ayos ng template, pinagdugtong ng blangkong linya. null = walang AI variable ang template.
     */
    private function aiText(FlowRun $run, string $template): ?string
    {
        $outputs = [];
        foreach ((array) ($run->graph['nodes'] ?? []) as $n) {
            if (($n['type'] ?? '') === 'ai' && ($n['config']['save_to'] ?? '') !== '') $outputs[ChatbotVars::norm((string) $n['config']['save_to'])] = true;
        }
        if (!$outputs || !preg_match_all(ChatbotVars::PATTERN, $template, $m)) return null;
        $vars = $run->vars();
        $found = false;
        $parts = [];
        foreach ($m[1] as $name) {
            $name = ChatbotVars::norm($name);
            if (!isset($outputs[$name])) continue;
            $found = true;
            if (trim((string) ($vars[$name] ?? '')) !== '') $parts[] = trim((string) $vars[$name]);
        }

        return $found ? mb_substr(implode("\n\n", $parts), 0, 2000) : null;
    }

    /** @return array{node: string, status: string, error: ?string, messages: array} */
    private function takeSendResult(FlowRun $run): array
    {
        $r = $run->sendResult;
        $run->sendResult = null;

        return $r;
    }

    public const RETRY_SECONDS = 3;

    /**
     * Isang ulit ng padalang itinuloy mula sa pool na tinanggihan ng Botcake (HTTP 5xx) o walang sagot (HTTP 0): bagong
     * ticket ng parehong laman pagkalipas ng RETRY_SECONDS (ang pila at rate ng page ay gaya ng ibang padala). Hindi inuulit
     * ang sagot ng Facebook (#551, #10…), ang 4xx, ang ulit mismo, at kapag wala nang pool. Ang dobleng mensahe (naihatid
     * pala ang una) ay mas mabuti kaysa sa nawala. null = walang ulit.
     */
    private function retrySend(string $nodeId, FlowRun $run, Outbox $outbox, array $res): ?array
    {
        if ($res['status'] !== 'failed' || !empty($res['retried']) || !BotcakeSendQueue::async($run, $outbox)) return null;
        $error = (string) $res['error'];
        $http = (int) ($res['http'] ?? 0);
        if (!($http >= 500 || ($http === 0 && str_ends_with($error, '(HTTP 0)'))) || preg_match('/#\d+|restrict/i', $error)) return null;
        if ($stop = $this->mismatch($run, $nodeId)) return $stop;

        $run->tags = $res['tags'] ?? null;
        // Sa iisang transaksyon: hindi makukuha ng pool ang ticket bago ang next_at at ang marka ng ulit.
        $id = DB::transaction(function () use ($run, $nodeId, $res) {
            $id = BotcakeSendQueue::submitChatbot($run, $nodeId, (array) $res['messages']);
            if ($id === null) return null;
            $row = DB::table(BotcakeSendQueue::TABLE)->where('request_id', $id);
            $ctx = (array) json_decode((string) $row->value('context'), true);
            $row->update(['next_at' => now()->addSeconds(self::RETRY_SECONDS), 'context' => json_encode(['retry' => 1] + $ctx, JSON_UNESCAPED_UNICODE)]);

            return $id;
        });
        if ($id === null) return null;
        $why = $http === 0 ? 'no answer' : 'HTTP ' . $http;
        $run->event('send_retry', $nodeId, ['after' => $why]);
        $run->sendPending = true;

        return ['port' => null, 'suspend' => true, 'note' => 'Send failed (' . $why . '); sending it again'];
    }

    /**
     * Pagkatapos ng padala ng send node (naghintay man o itinuloy mula sa pool): ang talaan ng takbo at ang "wait for
     * reply". Ang pumalyang padala ay hindi humihinto sa takbo: tuloy sa continue (o naka-park ang wait), at ang pumalyang
     * row ay nasa Inbox; kung hindi, ang susunod na mensahe ng customer ay magsisimula ulit sa Start. $res null = walang maipadala.
     */
    private function afterSend(array $node, array $c, FlowRun $run, ?array $res): array
    {
        $note = 'Nothing to send';
        $unreachable = false;
        if ($res !== null) {
            $messages = (array) $res['messages'];
            $run->sends[] = ['node' => $node['id'], 'messages' => $messages, 'status' => $res['status'], 'error' => $res['error']];
            // Ang laktaw dahil hindi maabot ang customer (CustomerReach) ay may sariling dahilan: hindi ito ang emergency stop.
            $unreachable = $res['status'] === 'skipped' && str_starts_with((string) $res['error'], CustomerReach::REASON);
            if ($res['status'] === 'skipped') $run->event('skipped', $node['id'], ['reason' => $unreachable ? (string) $res['error'] : 'replies off']);
            $note = $res['status'] === 'failed' ? 'Send failed: ' . $res['error'] . '; continued'
                : count($messages) . ' message' . (count($messages) === 1 ? '' : 's') . ' ' . $res['status'];
        }

        // Ang step ng sequence ay hindi naghihintay: ang wait (at ang timer) ng customer ay sa main flow ng page.
        if (!empty($c['wait']) && $run->startedBy !== null) {
            $run->event('skipped', $node['id'], ['reason' => 'a sequence step does not wait for a reply']);
            return ['port' => null, 'note' => $note . '; a sequence step does not wait for a reply'];
        }
        if (!empty($c['wait'])) {
            $run->fields->set(CustomerFields::WAIT, $run->flowId . ':' . $node['id']);
            // Hindi naihatid ang tanong (pumalya, o nilaktawan dahil hindi maabot): ang susunod na mensahe ay hindi sagot nito.
            if (($res['status'] ?? null) === 'failed' || $unreachable) $run->fields->set(CustomerFields::WAIT_UNSENT, $run->flowId . ':' . $node['id']);
            // Ang deadline ng skip (live lang: ang test customer ay walang tick). Ang wait na walang skip ay walang timer.
            $minutes = FlowGraph::skipMinutes($c);
            if (!$run->test) {
                if ($minutes) ChatbotWaits::park($run->fields->pageId, $run->fields->psid, $run->flowId, $node['id'], now()->addMinutes($minutes));
                else ChatbotWaits::forget($run->fields->pageId, $run->fields->psid);
            } elseif ($minutes) {
                // Test: ang deadline ay field ng test customer (hindi chatbot_waits, kaya hindi ito naaabot ng tick ng live).
                $run->fields->set(CustomerFields::TEST_SKIP, now()->addMinutes($minutes)->toIso8601String());
            } else {
                $run->fields->clear(CustomerFields::TEST_SKIP);
            }
            $run->event('waiting', $node['id'], $minutes ? ['skip_after' => FlowGraph::skipLabel($minutes)] : []);
            return ['port' => 'reply', 'note' => $note . '; waiting for the reply', 'suspend' => true];
        }

        return ['port' => 'continue', 'note' => $note];
    }

    private function set(array $node, array $c, FlowRun $run): array
    {
        $done = [];
        foreach ((array) ($c['ops'] ?? []) as $op) {
            $field = (string) ($op['field'] ?? '');
            switch ($op['op'] ?? 'set') {
                case 'clear_all':
                    $run->fields->clearAll();
                    $done[] = 'cleared all fields';
                    $run->event('field', $node['id'], ['op' => 'clear_all']);
                    break;
                case 'clear':
                    if ($field !== '') $run->fields->clear($field);
                    $done[] = "cleared {$field}";
                    if ($field !== '') $run->event('field', $node['id'], ['op' => 'clear', 'field' => $field]);
                    break;
                case 'append':
                    if ($field === '') break;
                    $v = $run->text((string) ($op['value'] ?? ''));
                    $old = (string) $run->fields->get($field);
                    $run->fields->set($field, $old === '' ? $v : $old . (string) ($op['separator'] ?? ', ') . $v);
                    $done[] = "appended to {$field}";
                    $run->event('field', $node['id'], ['op' => 'append', 'field' => $field, 'value' => $v]);
                    break;
                default:
                    if ($field === '') break;
                    $done[] = $this->setField($node, $field, (string) ($op['value'] ?? ''), $run);
            }
        }

        return ['port' => 'next', 'note' => $done ? implode(', ', $done) : 'No change'];
    }

    /** Itakda (palitan) ang field sa text na may laman na ang mga variable, at itala; ang ibinabalik ay ang tala ng hakbang. */
    private function setField(array $node, string $field, string $template, FlowRun $run): string
    {
        $v = $run->text($template);
        $run->fields->set($field, $v);
        $run->event('field', $node['id'], ['op' => 'set', 'field' => $field, 'value' => $v]);

        return "set {$field}";
    }

    /** "Clear AI memory": nakakalimutan ng AI ang usapan hanggang dito (walang binubura), at ang mga napiling field ay binubura. */
    private function clearAi(array $node, array $c, FlowRun $run): array
    {
        $run->forgetAi();
        $fields = array_values(array_filter((array) ($c['fields'] ?? []), fn ($f) => is_string($f) && $f !== ''));
        foreach ($fields as $f) $run->fields->clear($f);
        $run->event('ai_cleared', $node['id'], $fields ? ['fields' => implode(', ', $fields)] : []);

        return ['port' => 'next', 'note' => 'AI memory cleared' . ($fields ? '; cleared ' . implode(', ', $fields) : '')];
    }

    private function ai(array $node, array $c, FlowRun $run, Outbox $outbox): array
    {
        // Itinuloy pagkatapos ipadala ang sagot (botcake:send-pool): ang sagot ay nasagot at na-save na bago ang padala.
        if ($run->sendResult !== null && $run->sendResult['node'] === $node['id']) {
            $r = $this->takeSendResult($run);
            if ($retry = $this->retrySend($node['id'], $run, $outbox, $r)) return $retry;
            $run->sends[] = ['node' => $node['id'], 'messages' => $r['messages'], 'status' => $r['status'], 'error' => $r['error']];
            return ['port' => 'success', 'note' => 'AI answered' . (($c['save_to'] ?? '') !== '' ? ' into ' . $c['save_to'] : '')];
        }
        if ($run->aiAnswer !== null && $run->aiAnswer['node'] === $node['id']) {
            // Ang sagot ng pool (chatbot:ai-pool) sa tawag na nabilang na bago huminto ang takbo. Sinusuri ang ticket bago pa
            // ma-save sa field (ang sagot ng ibang customer ay hindi dapat mapunta kahit sa field).
            if ($stop = $this->mismatch($run, $node['id'])) return $stop;
            $res =['ok' => (bool) $run->aiAnswer['ok'], 'text' => (string) ($run->aiAnswer['text'] ?? ''), 'error' => $run->aiAnswer['error'] ?? null];
            $run->aiAnswer = null;
        } else {
            // Hangganan ng gastos: ang loop na may AI ay hihinto pagkatapos ng ilang tawag sa isang takbo.
            if ($run->aiCalls >= self::MAX_AI_CALLS) return ['port' => null, 'stop' => true, 'note' => 'Stopped: more than ' . self::MAX_AI_CALLS . ' AI calls in one run.'];
            $run->aiCalls++;
            $messages = [];
            $system = trim($run->text((string) ($c['system'] ?? '')));
            if ($system !== '') $messages[] = ['role' => 'system', 'content' => $system];
            foreach ($this->history($run, (int) ($c['history'] ?? 0)) as $m) $messages[] = $m;
            $messages[] = ['role' => 'user', 'content' => $run->text((string) ($c['user'] ?? '{{last_input}}'))];
            $model = (string) ($c['model'] ?? 'gpt-4o-mini');
            $maxTokens = (int) ($c['max_tokens'] ?? 250);

            // Walang load ang account ng page sa Forbeast (spec 210): walang tawag sa AI, ang failed port, at tuloy ang flow.
            if (app(ChatbotAiLoad::class)->stopped($run->pageName, (string) $run->pageId) !== null) {
                $res = ChatbotAiLoad::skipped($run, $node['id'], $model, $maxTokens);
            } else {
                // Hindi hinihintay ang sagot: ang ticket ay sa pool, at humihinto ang takbo (bakante agad ang worker).
                if (ChatbotAiQueue::async($run, $outbox)) {
                    $id = ChatbotAiQueue::submit($run, $node['id'], $model, $messages, $maxTokens);
                    $run->aiPending = true;
                    $run->event('ai_pending', $node['id'], ['model' => $model, 'request' => substr($id, 0, 8)]);
                    return ['port' => null, 'suspend' => true, 'note' => 'Waiting for the AI answer'];
                }
                $res = ChatbotMockAi::answer($run) ?? $this->ai->answer($run, $node['id'], $model, $messages, $maxTokens);
            }
        }
        if (!$res['ok']) {
            $run->event('ai', $node['id'], ['result' => 'failed', 'model' => (string) ($c['model'] ?? 'gpt-4o-mini'), 'error' => (string) $res['error']]);
            return ['port' => 'failed', 'note' => 'AI failed: ' . $res['error']];
        }
        $run->event('ai', $node['id'], ['result' => 'success', 'model' => (string) ($c['model'] ?? 'gpt-4o-mini'), 'saved_to' => (string) ($c['save_to'] ?? '')]);

        if (($c['save_to'] ?? '') !== '') $run->fields->set($c['save_to'], $res['text']);
        if (!empty($c['send'])) {
            if ($stop = $this->mismatch($run, $node['id'])) return $stop;
            $msg = [['type' => 'text', 'text' => mb_substr($res['text'], 0, 2000), 'ai_text' => mb_substr($res['text'], 0, 2000)]];
            $run->tags = ChatbotTags::forSend($run, [null]);
            if (BotcakeSendQueue::async($run, $outbox) && BotcakeSendQueue::submitChatbot($run, $node['id'], $msg) !== null) {
                $run->sendPending = true;
                return ['port' => null, 'suspend' => true, 'note' => 'AI answered; sending the answer'];
            }
            if (BotcakeSendQueue::sequenceAsync($run, $outbox)) return $this->handOffSequence($run, $node['id'], $msg);
            $sent = SequenceAttempt::around($run->sequenceTicket !== null ? fn () => ChatbotSequences::markSending($run) : null, fn () => $outbox->send($run, $node['id'], $msg));
            $run->sends[] = ['node' => $node['id'], 'messages' => $msg, 'status' => $sent['status'], 'error' => $sent['error']];
        }

        return ['port' => 'success', 'note' => 'AI answered' . (($c['save_to'] ?? '') !== '' ? ' into ' . $c['save_to'] : '')];
    }

    /**
     * Bago ang padala ng takbong itinuloy pagkatapos ng AI: ang page, PSID at chat ng takbo ay dapat kapareho ng ticket ng
     * sagot. Kapag hindi: walang padala, hihinto ang takbo, event ai_mismatch at ERROR log (mga id lang, walang text).
     * @return array|null ang resulta ng node na humihinto, o null kapag tugma (o hindi itinuloy na takbo)
     */
    private function mismatch(FlowRun $run, string $nodeId): ?array
    {
        $t = $run->ticket;
        if ($t === null) return null;
        $same = (string) $t['page_id'] === (string) $run->pageId && (int) $t['page_id'] === $run->fields->pageId
            && (int) $t['psid'] === $run->fields->psid && (string) $t['psid'] === $run->psid()
            && ($t['chat_id'] === null || (int) $t['chat_id'] === (int) $run->chatId);
        if ($same) return null;

        $ids = ['request' => (string) $t['request_id'], 'ticket_page' => (string) $t['page_id'], 'ticket_psid' => (string) $t['psid'], 'ticket_chat' => (string) ($t['chat_id'] ?? ''),
            'run_page' => (string) $run->pageId, 'run_psid' => (string) $run->fields->psid, 'run_chat' => (string) ($run->chatId ?? '')];
        Log::error('chatbot: AI answer ticket mismatch, nothing sent', $ids + ['flow' => $run->flowId, 'node' => $nodeId]);
        $run->event('ai_mismatch', $nodeId, $ids);

        return ['port' => null, 'stop' => true, 'note' => 'Stopped: the AI answer belongs to another customer (nothing sent).'];
    }

    /**
     * Ang huling N mensahe ng customer (botcake_chats, bago ang chat na ito) at ng ating mga naipadalang sagot, sa
     * ayos ng oras, pagkatapos lang ng "Clear AI memory" (__ai_since). Sa Test: ang usapan ng test customer.
     * @return array<int, array{role: string, content: string}>
     */
    private function history(FlowRun $run, int $n): array
    {
        if ($n <= 0) return [];
        // Test: ang usapan ng test customer (TestHistory), at ang mga naipadala na sa takbong ito (pagkatapos ng clear).
        if ($run->test) {
            $sent = array_map(fn ($s) => ['role' => 'assistant', 'content' => TestHistory::text($s['messages'])], array_slice($run->sends, $run->aiClearedAt ?? 0));
            $all = array_values(array_filter(array_merge(TestHistory::read($run->fields), $sent), fn ($m) => trim($m['content']) !== ''));

            return array_slice($all, -$n);
        }
        $psid = (string) $run->fields->psid;
        $since = $run->aiSince();

        $in = BotcakeChat::active()->where('page_id', $run->pageId)->where('psid', $psid)
            ->when($run->chatId, fn ($q) => $q->where('id', '<', $run->chatId))
            ->when($since, fn ($q) => $q->where('id', '>', $since['chat']))
            ->orderByDesc('id')->limit($n)->get(['message', 'received_at'])->toBase() // ang walang laman na Eloquent collection ay hindi ma-merge sa mga array (getKey)
            ->map(fn ($c) => ['at' => (string) $c->received_at, 'role' => 'user', 'content' => (string) $c->message]);
        $out = ChatbotReply::where('psid', (int) $psid)->where('page_id', (int) $run->pageId)->where('kind', 'send')->where('status', 'sent')
            ->when($since, fn ($q) => $q->where('id', '>', $since['reply']))
            ->orderByDesc('id')->limit($n)->get(['content', 'sent_at'])
            ->map(fn ($r) => ['at' => (string) $r->sent_at, 'role' => 'assistant', 'content' => TestHistory::text((array) $r->content)]);

        return $in->merge($out)->filter(fn ($m) => trim($m['content']) !== '')->sortBy('at')->values()->take(-$n)
            ->map(fn ($m) => ['role' => $m['role'], 'content' => $m['content']])->all();
    }

    private function sheet(array $node, array $c, FlowRun $run, Outbox $outbox): array
    {
        $id = FlowGraph::spreadsheetId((string) ($c['sheet'] ?? ''));
        if ($id === null) return ['port' => 'failed', 'note' => 'No spreadsheet link or ID'];
        $tab = trim((string) ($c['tab'] ?? '')) ?: 'Sheet1';

        $vars = $run->vars();
        $row = array_map(fn ($t) => ChatbotVars::sheetCell((string) $t, $vars), (array) ($c['columns'] ?? []));

        // Order encode (spec 130): live = hindi isinusulat sa sheet, ine-encode ng Likha; shadow = isinusulat gaya ng dati at may kasamang encode.
        $encode = app(FlowHook::class);
        $mode = $encode->mode($run, $tab);
        if ($mode === 'live' && BotcakeOutbox::enabled() && $encode->live($run, $id, $tab, $row)) {
            BotcakeOutbox::record((int) $run->pageId, (int) $run->fields->psid, $run->chatId, $run->flowId, $node['id'], 'sheet',
                ['sheet' => $id, 'tab' => $tab, 'row' => $row, 'note' => FlowHook::NOTE], 'skipped');
            $run->sheetRows[] = ['node' => $node['id'], 'sheet' => $id, 'tab' => $tab, 'row' => $row, 'status' => 'skipped', 'error' => null, 'note' => FlowHook::NOTE];
            $run->event('sheet', $node['id'], ['result' => 'skipped', 'error' => '']);

            return ['port' => 'next', 'note' => 'Row skipped: ' . FlowHook::NOTE];
        }

        $res = $outbox->appendRow($run, $node['id'], $id, $tab, $row);
        if ($mode === 'shadow' && $res['status'] === 'sent') $encode->shadow($run, $id, $tab, $row, $res['range'] ?? null);
        $run->sheetRows[] = ['node' => $node['id'], 'sheet' => $id, 'tab' => $tab, 'row' => $row, 'status' => $res['status'], 'error' => $res['error']] + array_filter(['note' => $res['note'] ?? null]);
        $run->event('sheet', $node['id'], ['result' => ['sent' => 'written', 'failed' => 'failed', 'skipped' => 'skipped'][$res['status']] ?? $res['status'], 'error' => (string) $res['error']]);
        if ($res['status'] === 'failed') return ['port' => 'failed', 'note' => 'Sheet failed: ' . $res['error']];

        return ['port' => 'next', 'note' => 'Row ' . $res['status']];
    }

    /**
     * Encode order (spec 132): ang order ay ine-encode ng Likha mismo. Gagawa ng A..I row gaya ng Sheet step, ila-queue ang
     * EncodeOrder (mode live) at tuloy agad sa next; hindi hinihintay ang GPT. Pumapalya lang (failed) kapag hindi na maisulat
     * kahit saan ("Write to Google Sheet instead" na pumalya rin). Ang Test tab ay hindi nag-e-encode.
     */
    private function encodeOrder(array $node, array $c, FlowRun $run, Outbox $outbox): array
    {
        $vars = $run->vars();
        $row = array_map(fn ($k) => ChatbotVars::sheetCell((string) ($c[$k] ?? ''), $vars), FlowGraph::ENCODE_FIELDS);
        $row[] = ''; // I = status, binubuo ng sheet
        $sheet = FlowGraph::spreadsheetId((string) ($c['sheet'] ?? ''));
        $tab = trim((string) ($c['tab'] ?? '')) ?: FlowHook::TAB;
        $also = !empty($c['also_sheet']) && $sheet !== null;
        $instead = ($c['on_failure'] ?? 'sheet') !== 'continue' && $sheet !== null;
        $id = $node['id'];
        $log = fn (string $status, ?string $error, string $note) => $run->sheetRows[] = ['node' => $id, 'sheet' => $sheet ?? '', 'tab' => $tab, 'row' => $row, 'status' => $status, 'error' => $error, 'note' => $note];
        $append = function () use ($outbox, $run, $id, $sheet, $tab, $row, $log) {
            $res = $outbox->appendRow($run, $id, $sheet, $tab, $row);
            $log($res['status'], $res['error'], $res['note'] ?? 'Sheet row ' . $res['status']);

            return $res;
        };

        if ($run->test) {
            $log('test', null, 'Test: would encode the order');
            if ($also) $append();
            $run->event('encode_order', $id, ['result' => 'test']);

            return ['port' => 'next', 'note' => 'Test: would encode the order'];
        }
        if (!BotcakeOutbox::enabled()) {
            BotcakeOutbox::record((int) $run->pageId, (int) $run->fields->psid, $run->chatId, $run->flowId, $id, 'sheet', ['sheet' => $sheet, 'tab' => $tab, 'row' => $row], 'skipped', BotcakeOutbox::SWITCHED_OFF);
            $run->event('encode_order', $id, ['result' => 'skipped']);

            return ['port' => 'next', 'note' => BotcakeOutbox::SWITCHED_OFF];
        }

        $encode = app(FlowHook::class);
        $run->runId ??= bin2hex(random_bytes(4));
        if ($encode->hasNode($run, $id)) {
            $run->event('encode_order', $id, ['result' => 'already_queued']);

            return ['port' => 'next', 'note' => 'Already encoded in this run'];
        }

        // Isang sheet row kada customer kada araw: ang sagot o ulit na order ay hindi na isinusulat (pati ng fallback).
        $done = $also && $encode->sheetDone($run);
        $wrote = $also && !$done && $append()['status'] === 'sent';
        if ($encode->node($run, $id, $instead ? $sheet : FlowHook::NODE_SHEET, $tab, $row, $wrote || $done)) {
            BotcakeOutbox::record((int) $run->pageId, (int) $run->fields->psid, $run->chatId, $run->flowId, $id, 'sheet',
                ['sheet' => $sheet, 'tab' => $tab, 'row' => $row, 'note' => FlowHook::NOTE], 'skipped');
            $log('skipped', null, FlowHook::NOTE);
            $run->event('encode_order', $id, ['result' => 'queued']);

            return ['port' => 'next', 'note' => 'Order queued: ' . FlowHook::NOTE];
        }

        // Hindi na-queue: ang row ay nasa sheet na, o isusulat doon ("Write to Google Sheet instead"), o sasabihin na hindi nai-save.
        if ($wrote || $done || ($instead && ($res = $append())['status'] === 'sent')) {
            $run->event('encode_order', $id, ['result' => 'sheet_instead']);

            return ['port' => 'next', 'note' => 'Encode could not be queued: the row was written to the sheet instead'];
        }
        if ($instead) {
            $run->event('encode_order', $id, ['result' => 'failed', 'error' => (string) $res['error']]);

            return ['port' => 'failed', 'note' => 'Encode could not be queued and the sheet failed: ' . $res['error']];
        }
        $run->event('encode_order', $id, ['result' => 'not_saved']);

        return ['port' => 'next', 'note' => 'Warning: the order was NOT saved (the encode could not be queued)'];
    }

    /**
     * Upload to macro: ang hilaw na order row sa macro_output (Insert o Update), walang encode at walang sheet; ang
     * Encode order ng parehong takbo ang nag-e-encode nito. Hindi binabasa ang shadow/live ng page. Ang Test tab at ang
     * nakapatay na replies ay walang sinusulat. Ang "order" (counts_order) ay kapag may row na naisulat o nadugtungan lang.
     */
    private function uploadMacro(array $node, array $c, FlowRun $run): array
    {
        $vars = $run->vars();
        $row = array_map(fn ($k) => ChatbotVars::sheetCell((string) ($c[$k] ?? ''), $vars), FlowGraph::ENCODE_FIELDS);
        $row[] = ''; // I = status
        // Ang "Ad ID" ng step; ang lumang step na walang key ay {{ad_id}}, ang sadyang binura ay walang ad id.
        $adText = trim(ChatbotVars::interpolate(array_key_exists('ad_id', $c) ? (string) $c['ad_id'] : '{{ad_id}}', $vars));
        $adId = Upload::adId($adText);
        $adNote = $adText !== '' && $adId === null ? ['ad_note' => Upload::AD_NOT_SAVED] : [];
        $mode = ($c['mode'] ?? '') === 'update' ? 'update' : 'insert';
        $id = $node['id'];

        if ($run->test) {
            $run->event('upload_macro', $id, ['result' => 'test']);

            return ['port' => 'next', 'note' => 'Test: would ' . $mode, 'no_order' => true];
        }
        if (!BotcakeOutbox::enabled()) {
            $run->event('upload_macro', $id, ['result' => 'skipped']);

            return ['port' => 'next', 'note' => BotcakeOutbox::SWITCHED_OFF, 'no_order' => true];
        }
        $run->runId ??= bin2hex(random_bytes(4));
        try {
            $r = app(Upload::class)->run($run, $id, $row, $mode, ($c['if_not_found'] ?? '') === 'skip' ? 'skip' : 'insert', $adId);
        } catch (Throwable $e) {
            if (!$e instanceof LockTimeoutException) report($e);
            $note = $e instanceof LockTimeoutException ? 'The order was not saved: another upload or encode of this customer is still running' : 'The order could not be saved';
            $run->event('upload_macro', $id, ['result' => 'failed', 'error' => $note]);

            return ['port' => 'failed', 'note' => $note];
        }
        $run->orderVars = null; // ang order_* ay binabasa ulit (may bagong row o usapan)
        if ($r['result'] === 'skipped') {
            $run->event('upload_skipped', $id);

            return ['port' => 'next', 'note' => $r['note'], 'no_order' => true];
        }
        $run->event('upload_macro', $id, ['result' => $r['result'], 'row' => (string) $r['row']] + ($r['result'] === 'not_accepted' ? ['error' => $r['note']] : []) + $adNote);

        return ['port' => 'next', 'note' => $r['note']] + (in_array($r['result'], ['inserted', 'updated'], true) ? [] : ['no_order' => true]);
    }

    /**
     * Encode order: ine-queue ang encode ng row ng order (FlowEncode) at tuloy agad sa next; ang resulta ay nasa mga order_*
     * variable kapag tapos na. Kapag naka-on ang "Wait for the result" (spec 315): humihinto rito hanggang tapos ang encode (at
     * si Astra) o lampas sa max wait (EncodeWait), saka next o timeout. Ang Test tab ay walang ine-queue at hindi naghihintay.
     */
    private function encodeMacro(array $node, array $c, FlowRun $run): array
    {
        $id = $node['id'];
        if ($run->aiAnswer !== null && $run->aiAnswer['node'] === $id) {
            if ($stop = $this->mismatch($run, $id)) return $stop;
            $answer = $run->aiAnswer;
            $run->aiAnswer = null;
            // Ang ticket ng lumang paghihintay (137, walang max wait): naka-queue na noon ang encode, kaya tuloy lang.
            if (!isset($answer['wait'])) return ['port' => 'next', 'note' => 'The encode runs in the background'];
            $wired = in_array('timeout', FlowGraph::ports($node), true)
                && collect((array) ($run->graph['edges'] ?? []))->contains(fn ($e) => ($e['from'] ?? null) === $id && ($e['port'] ?? null) === 'timeout');

            return EncodeWait::resumed($run, $id, $answer, $wired);
        }
        if ($run->test) {
            $run->event('encode_macro', $id, ['result' => 'test']);

            return ['port' => 'next', 'note' => 'Test: would encode'];
        }
        if (!BotcakeOutbox::enabled()) {
            $run->event('encode_macro', $id, ['result' => 'skipped']);

            return ['port' => 'next', 'note' => BotcakeOutbox::SWITCHED_OFF];
        }
        $run->runId ??= bin2hex(random_bytes(4));
        $r = app(FlowEncode::class)->start($run, $id, $c);
        $run->orderVars = null; // ang order_* ay binabasa ulit (naka-queue na ang encode)
        $encode = $r['encode'] ?? null;
        unset($r['encode']);
        // Naghihintay lang kapag may encode na naka-queue o tumatakbo para sa row (ang final na row ay alam na ang resulta).
        if (!empty($c['wait_result']) && $encode !== null) return EncodeWait::begin($run, $id, $encode, EncodeWait::seconds($c), $r);

        return $r;
    }

    public static function isUrl(string $v): bool
    {
        return (bool) filter_var($v, FILTER_VALIDATE_URL) && in_array(strtolower((string) parse_url($v, PHP_URL_SCHEME)), ['http', 'https'], true);
    }
}
