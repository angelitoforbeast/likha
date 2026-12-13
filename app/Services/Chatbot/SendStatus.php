<?php

namespace App\Services\Chatbot;

use App\Models\ChatbotReply;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Ang send_status event ng Forbeast: kailan talaga naipadala sa customer ang isang padala (sent, partial, failed). Itinutugma
 * sa reply ayon sa client_ref; ang lumang reply na walang client_ref (bago ito naitala) ay ang pinakamalapit na hindi pa
 * kumpirmado sa parehong page + PSID (±10 minuto mula sa accepted_at). Isang beses lang: ang ulit ay walang binabago. Ang
 * failed at partial ay nagiging status at error ng reply, gaya ng pumalyang padala ng Botcake (may Meta code sa error).
 */
class SendStatus
{
    public const STATUSES = ['sent', 'partial', 'failed'];
    /** Ang may naipadala sa customer (ang partial ay may naipadala rin). */
    public const DELIVERED = ['sent', 'partial'];
    private const NEAR_SECONDS = 600;
    /**
     * May client_ref pero wala pang reply: ang 202 ng gateway ay maaaring hindi pa nababasa ng nagpadala (ang row ay
     * isinusulat pagkatapos ng sagot), kaya HandleGatewayEvent ang susubok ulit. Hindi ito binibilang.
     */
    public const NOT_YET = 'send_status_not_yet';

    /**
     * @return string ang bibilangin: send_status, send_status_repeat, send_status_unknown o send_status_bad; o NOT_YET
     * Spec 368b: handled as the company of the reply's page (its settings and keys for the failover and the watch); with
     * one company that is the current company and nothing changes.
     */
    public function receive(array $e): string
    {
        $s = $e['send'];
        if (!ChatbotReply::hasConfirm() || !ctype_digit((string) $e['page_id'])) return 'send_status_unknown';
        // After the guard, as at the base: an event without a page id is unknown before any company is looked up.
        $co = PageCompany::ofId((string) $e['page_id']);
        if ($co === null) return 'send_status_unknown'; // spec 368c D9/D6 (PageCompany)
        if ($co !== Company::current()) return Company::as($co, fn () => $this->receive($e));
        if (!in_array($s['status'], self::STATUSES, true)) return 'send_status_bad';

        $reply = $this->match($e);
        if ($reply === null) return $s['client_ref'] !== null && $s['client_ref'] !== '' ? self::NOT_YET : 'send_status_unknown';
        if ($reply->confirmed_status !== null) return 'send_status_repeat';

        $status = $s['status'];
        $set = ['confirmed_status' => $status, 'confirmed_at' => ($status === 'failed' ? null : self::time($s['sent_at'])) ?? now()->format('Y-m-d H:i:s')];
        if ($status !== 'sent') $set += ['status' => $status, 'error' => mb_substr(self::error($s), 0, 255)];
        if ($reply->client_ref === null && $s['client_ref'] !== null && $s['client_ref'] !== '') $set['client_ref'] = $s['client_ref'];
        // Spec 366: in the same once-only update, so a repeat changes neither.
        if (ChatbotReply::hasLife()) {
            $ids = ReplyLife::messageIds($s['message_ids'] ?? null);
            if ($ids !== null) $set['message_ids'] = json_encode($ids, JSON_UNESCAPED_UNICODE);
            $errorCode = $status !== 'sent' ? ReplyLife::errorCode($s['error_code'] ?? null) : null;
            if ($errorCode !== null) $set['error_code'] = $errorCode;
        }

        if (DB::table('chatbot_replies')->where('id', $reply->id)->whereNull('confirmed_status')->update($set) !== 1) return 'send_status_repeat';
        // Walang naihatid sa customer: kung ang padala ay ang tanong na hinihintay pa ang sagot, itatanong ulit.
        if ($status === 'failed' || ($status === 'partial' && $s['sent_count'] === 0)) $this->unsent($reply);
        // Spec 324: with the failover on, the gateway's own #2022 is not proof of a page block (Botcake's try decides,
        // GatewayFailover); a delivery still clears a restriction as before.
        $failover = GatewayFailover::on();
        if (!$failover || $status !== 'failed') app(PageRestriction::class)->note((int) $reply->page_id, $status === 'failed' ? 'failed' : 'sent', $set['error'] ?? null);
        if ($status === 'failed') CustomerReach::note((int) $reply->page_id, (string) $reply->psid, $set['error'] ?? null);
        $code = isset($s['error_code']) && is_numeric($s['error_code']) ? (int) $s['error_code'] : null;
        $sub = isset($s['error_subcode']) && is_numeric($s['error_subcode']) ? (int) $s['error_subcode'] : null;
        // Ang palya ng koneksyon ng page sa Meta (hal. #190) ay ebidensya ng lipat, gaya ng palya sa mismong padala.
        if ($status !== 'sent') {
            try {
                app(ForbeastWatch::class)->afterResult((int) $reply->page_id, $reply->via ?? null, $code, $sub, $s['error'] ?? null);
            } catch (Throwable $e) {
                report($e);
            }
        }
        // Spec 324: the failed reply goes once to Botcake (queued); a final "sent" ends the page's run, or counts as a probe.
        if ($failover) {
            try {
                $fo = app(GatewayFailover::class);
                if ($status === 'failed' && ($row = ChatbotReply::find($reply->id)) !== null) {
                    $fo->afterFailure($row, GatewayFailover::failureOf($code, $sub, $s['error'] ?? null, 0, null, $s['message'] ?? null));
                } elseif ($status === 'sent') {
                    $fo->delivered($reply);
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
        // Bawat kumpirmadong resulta ay binibilang sa 10 minutong window ng page (ang hindi kilalang error ng Meta).
        try {
            app(ForbeastWatch::class)->tallyResult((int) $reply->page_id, $reply->via ?? null, ForbeastWatch::replyType($reply), $status !== 'sent', $code, $sub);
        } catch (Throwable $e) {
            report($e);
        }

        return 'send_status';
    }

    /**
     * Ang tanong ng hakbang na naghihintay (__wait) ay hindi naihatid: ang susunod na mensahe ng customer ay hindi ang sagot
     * nito (WAIT_UNSENT; FlowEngine ang nagtatanong ulit). Kapag lumipat na ang paghihintay (sumagot, ibang hakbang), wala.
     * Ang pagkabigo rito ay hindi pumipigil sa talaan ng send_status.
     */
    private function unsent(object $reply): void
    {
        try {
            if ($reply->kind !== 'send' || $reply->flow_id === null || $reply->node_id === null || !ctype_digit((string) $reply->psid)) return;
            $fields = new CustomerFields((int) $reply->page_id, (int) $reply->psid);
            $wait = $reply->flow_id . ':' . $reply->node_id;
            if ($fields->get(CustomerFields::WAIT) === $wait) $fields->set(CustomerFields::WAIT_UNSENT, $wait);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function match(array $e): ?object
    {
        $s = $e['send'];
        $q = fn () => DB::table('chatbot_replies')->where('page_id', (int) $e['page_id'])->whereIn('kind', ['send', 'manual']);
        // chat_id at sequence_id: ang uri ng padala (ForbeastWatch::replyType). Ang sequence_id ay mas lumang migration kaysa
        // sa confirmed_at (hasConfirm sa itaas), kaya laging nandiyan dito.
        $cols = ['id', 'client_ref', 'confirmed_status', 'sent_at', 'kind', 'page_id', 'psid', 'flow_id', 'node_id', 'chat_id', 'sequence_id', ...(ChatbotReply::hasVia() ? ['via'] : [])];
        if ($s['client_ref'] !== null && $s['client_ref'] !== '') {
            $r = $q()->where('client_ref', $s['client_ref'])->first($cols);
            if ($r) return $r;
        }
        $accepted = self::time($s['accepted_at']);
        if ($accepted === null || !ctype_digit((string) $e['psid'])) return null;
        $at = strtotime($accepted);

        return $q()->where('psid', (int) $e['psid'])->whereNull('client_ref')->whereNull('confirmed_status')->whereIn('via', Gateways::ALL)
            ->where('status', 'sent')->whereBetween('sent_at', [date('Y-m-d H:i:s', $at - self::NEAR_SECONDS), date('Y-m-d H:i:s', $at + self::NEAR_SECONDS)])
            ->get($cols)->sortBy(fn ($r) => [abs(strtotime($r->sent_at) - $at), $r->id])->first();
    }

    /** Ang ISO na oras ng Forbeast (UTC) bilang oras ng app; null kapag wala o sira. */
    private static function time(?string $v): ?string
    {
        if ($v === null || $v === '') return null;
        try {
            return Carbon::parse($v)->timezone(config('app.timezone'))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    /** Ang error gaya ng sa Botcake: ang sinabi ng Meta at ang code nito sa (#…), para pareho ang bilang ng dahilan. */
    private static function error(array $s): string
    {
        $head = $s['status'] === 'failed' ? 'Forbeast could not send' : 'Forbeast sent ' . (int) $s['sent_count'] . ' of ' . (int) $s['message_count'];

        return $head . ($s['error'] !== null && $s['error'] !== '' ? ': "' . mb_substr($s['error'], 0, 150) . '"' : '')
            . ($s['error_code'] !== null ? ' (#' . $s['error_code'] . ')' : '') . ($s['error_subcode'] !== null ? ' subcode ' . $s['error_subcode'] : '');
    }
}
