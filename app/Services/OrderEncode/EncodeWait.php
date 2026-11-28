<?php

namespace App\Services\OrderEncode;

use App\Jobs\ResumeChatbotAi;
use App\Models\OrderEncode;
use App\Services\Chatbot\ChatbotAiPool;
use App\Services\Chatbot\ChatbotAiQueue;
use App\Services\Chatbot\CustomerFields;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\FlowRun;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Ang "Wait for the result (and Astra)" ng Encode order (spec 315): humihinto ang takbo gaya ng AI step na naghihintay, at
 * itinutuloy sa parehong step kapag tapos na ang encode ng row (at si Astra kapag naka-queue), o kapag lumampas sa max wait.
 * Ang hinihintay ay ang lumang ticket ng 137 sa chatbot_ai_requests (model "order-encode", status "encoding": hindi ito
 * kinukuha ng AI pool), kaya ang mga bagong chat ng customer ay naghihintay din (__ai) at ang pagtuloy ay sa ResumeChatbotAi,
 * isang beses lang. Walang bagong table o column.
 *
 * Ang ticket ay tinatapos ng settle(): agad pagkatapos ng encode (Runner), ni Astra (FlowEncode::afterAstra) at ng pumalyang
 * encode (Runner::fail), at ng sweep ng AI pool kada 5 s (ang nawalang job at ang lampas sa deadline). Answered = tapos ang
 * encode ("done" o "failed"); failed = walang resulta sa max wait.
 */
class EncodeWait
{
    public const LATE = 'The encode did not finish in time.';

    /** Ang max wait ng config (FlowGraph::cleanConfig), sa loob ng 30..600 s. */
    public static function seconds(array $c): int
    {
        return max(FlowGraph::ENCODE_WAIT_MIN, min(FlowGraph::ENCODE_WAIT_MAX, is_numeric($c['max_wait'] ?? null) ? (int) $c['max_wait'] : FlowGraph::ENCODE_WAIT));
    }

    /**
     * Bakit hindi maaaring maghintay ang takbong ito (null = maaari): naghihintay lang kapag maitutuloy (main flow, o sequence
     * step na hawak ang subscription) at buhay ang AI pool (ang sweep nito ang tumatapos sa lampas sa deadline).
     */
    public static function cannot(FlowRun $run): ?string
    {
        if ($run->test) return 'Test';
        if ($run->startedBy !== null && empty($run->sequenceTicket['subscription_id'])) return 'this run cannot be resumed';
        if (!Schema::hasTable(ChatbotAiQueue::TABLE)) return 'no ticket table yet';
        if (!ChatbotAiPool::alive()) return 'the AI pool is not running';

        return null;
    }

    /**
     * Hintayin ang encode $o (ang kai-queue lang, o ang naka-queue/tumatakbo na para sa row): ang ticket, ang marka ng
     * customer, at humihinto ang takbo. Kapag hindi maaari: ang resulta ng step ay gaya ng 143 (next agad), may tala.
     * @param array{port: string, note: string} $queued ang resulta ng FlowEncode::start
     * @return array{port: ?string, note: string, suspend?: bool}
     */
    public static function begin(FlowRun $run, string $nodeId, OrderEncode $o, int $seconds, array $queued): array
    {
        if (($why = self::cannot($run)) !== null) {
            $run->event('encode_wait', $nodeId, ['result' => 'not_waiting', 'reason' => $why]);

            return ['port' => $queued['port'], 'note' => $queued['note'] . '; not waiting: ' . $why];
        }
        $request = (string) Str::uuid();
        $run->runId ??= bin2hex(random_bytes(4));
        $sequence = $run->sequenceTicket ? ['sequence' => array_diff_key($run->sequenceTicket, ['moved' => 1, 'released' => 1, 'error' => 1])] : [];
        DB::table(ChatbotAiQueue::TABLE)->insert([
            'request_id' => $request, 'page_id' => (int) $run->pageId, 'psid' => $run->fields->psid, 'chat_id' => $run->chatId,
            'flow_id' => $run->flowId, 'node_id' => $nodeId, 'run_id' => $run->runId, 'page_name' => $run->pageName, 'model' => FlowEncode::MODEL,
            'messages' => '[]', 'max_tokens' => 0,
            'context' => json_encode(['input' => $run->input, 'full_name' => $run->fullName, 'received_at' => $run->receivedAt, 'ai_calls' => $run->aiCalls,
                'steps' => $run->steps, 'ad_group' => $run->adGroup, 'row_id' => (int) $o->macro_output_id, 'order_encode' => (int) $o->id, 'wait' => $seconds] + $sequence,
                JSON_UNESCAPED_UNICODE),
            'status' => FlowEncode::STATUS, 'deadline_at' => now()->addSeconds($seconds), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $run->fields->set(CustomerFields::AI, $request);
        $run->aiPending = true;
        $run->encodeWait = $seconds;
        $run->event('encode_wait', $nodeId, ['result' => 'waiting', 'row' => (string) $o->macro_output_id, 'wait' => $seconds, 'request' => substr($request, 0, 8)]);

        return ['port' => null, 'suspend' => true, 'note' => $queued['note'] . '; waiting for the result (up to ' . $seconds . ' s)'];
    }

    /**
     * Itinuloy ang takbo ($answer ng ResumeChatbotAi: ok, text, wait, waited): tapos ang encode → next; pumalya o walang
     * resulta sa max wait → timeout kapag may wire, kung hindi next. Ang order_* ay binabasa ulit.
     * @return array{port: string, note: string}
     */
    public static function resumed(FlowRun $run, string $nodeId, array $answer, bool $timeoutWired): array
    {
        $run->orderVars = null;
        $done = $answer['ok'] && $answer['text'] === 'done';
        $why = $done ? null : ($answer['ok'] ? 'The encode failed' : 'No result in ' . (int) $answer['wait'] . ' s: the encode goes on in the background');
        $run->event('encode_macro', $nodeId, ['result' => $done ? 'waited' : 'timeout', 'row' => (string) ($answer['row'] ?? ''), 'waited' => (int) $answer['waited']] + ($why ? ['error' => $why] : []));
        if ($done) return ['port' => 'next', 'note' => 'The encode finished after ' . (int) $answer['waited'] . ' s'];

        return ['port' => $timeoutWired ? 'timeout' : 'next', 'note' => $why];
    }

    /**
     * Ang aiAnswer ng takbong itinuloy (ChatbotRunner::resumeAi, ChatbotSequences::resumeEncode) mula sa ticket. Ang "wait" at
     * "waited" ay sa ticket ng spec 315 lang; ang naiwang ticket ng 137 ay wala nito (tuloy lang sa next).
     */
    public static function answer(object $row): array
    {
        $ctx = (array) json_decode((string) $row->context, true);
        $waited = (int) round(abs(Carbon::parse($row->created_at)->diffInSeconds(Carbon::parse($row->answered_at ?? now()))));

        return ['node' => (string) $row->node_id, 'ok' => $row->status === 'answered', 'text' => (string) $row->answer, 'error' => $row->error ?? 'The encode did not finish.',
            'encode' => true, 'row' => $ctx['row_id'] ?? null] + (isset($ctx['wait']) ? ['wait' => (int) $ctx['wait'], 'waited' => $waited] : []);
    }

    /**
     * Tapusin ang mga naghihintay na ticket na tapos na ang encode (o lampas na sa deadline), at ang resume ng bawat isa.
     * $rowId: ang sa row lang na iyon (pagkatapos ng encode o ni Astra). @return int ilan ang natapos
     */
    public static function settle(?int $rowId = null): int
    {
        if (!Schema::hasTable(ChatbotAiQueue::TABLE)) return 0;

        return self::settleRows(DB::table(ChatbotAiQueue::TABLE)->where('status', FlowEncode::STATUS)->orderBy('id')->limit(500)->get(), $rowId);
    }

    /** settle() pagkatapos ng isang job, na hindi kailanman nagpapapalya sa job. */
    public static function wake(?int $rowId): void
    {
        if (!$rowId) return;
        try {
            self::settle($rowId);
        } catch (Throwable $e) {
            report($e); // ang sweep ng AI pool ang tatapos dito
        }
    }

    /** @param Collection<int, object> $rows ang mga ticket na "encoding" */
    public static function settleRows(Collection $rows, ?int $rowId = null): int
    {
        $n = 0;
        foreach ($rows as $row) {
            $ctx = (array) json_decode((string) $row->context, true);
            if ($rowId !== null && (int) ($ctx['row_id'] ?? 0) !== $rowId) continue;
            $late = Carbon::parse($row->deadline_at)->lte(now());
            if (isset($ctx['order_encode'])) {
                $o = OrderEncode::find((int) $ctx['order_encode']);
                $state = $o ? OrderVars::state($o) : 'failed';
                $finished = !in_array($state, ['queued', 'running'], true);
                if (!$finished && !$late) continue;
                $values = $finished ? ['status' => 'answered', 'answer' => $state === 'done' ? 'done' : 'failed', 'error' => null] : ['status' => 'failed', 'error' => self::LATE];
            } else {
                // Ang naiwang ticket ng lumang paghihintay (137): sa deadline lang, ang resulta ng encode kapag naitabi.
                if (!$late) continue;
                $values = $row->answer !== null ? ['status' => 'answered', 'error' => null] : ['status' => 'failed', 'error' => self::LATE];
            }
            $ok = DB::table(ChatbotAiQueue::TABLE)->where('id', $row->id)->where('status', FlowEncode::STATUS)->update($values + ['answered_at' => now(), 'updated_at' => now()]);
            if ($ok === 1) {
                ResumeChatbotAi::dispatch(ChatbotAiQueue::ticket($row));
                $n++;
            }
        }

        return $n;
    }
}
