<?php

namespace App\Services\Chatbot;

use Illuminate\Support\Facades\DB;

/**
 * Ang mga customer field ng isang page + PSID sa chatbot_customer_values: isang row kada key, pinapalitan sa lugar
 * (upsert). Ang key ay naka-norm (ChatbotVars::norm). Ang "__" sa unahan ay run state (__wait, __last_chat), hindi
 * customer field: hindi ito lumalabas sa variables at hindi binubura ng "clear all fields" maliban sa __wait (at __wait_unsent).
 */
class CustomerFields
{
    public const WAIT = '__wait';
    public const WAIT_UNSENT = '__wait_unsent'; // ang __wait na ang tanong ay hindi naihatid (pumalya ang padala): itatanong ulit, hindi sagot ang susunod na mensahe
    public const LAST_CHAT = '__last_chat';
    public const BOT_PAUSED = '__bot_paused'; // '1' = tao ang sumasagot sa customer na ito (/chatbot/inbox): walang takbo ang bot
    public const AI = '__ai'; // request_id ng AI step na hinihintay pa ang sagot (chatbot:ai-pool): naghihintay ang mga bagong chat
    public const TEST_PSID = 0; // ang test customer ng Test tab
    public const TEST_SKIP = '__test_skip_at'; // Test tab: kailan lalaktawan ang hinihintay (ang Test page ang nagpapatakbo, hindi ang tick)
    public const TEST_HISTORY = '__test_history'; // Test tab: ang usapan ng test customer (JSON) para sa AI step
    public const LAST_MESSAGE_AT = '__last_message_at'; // ang huling mensahe ng customer sa site na pinanggalingan ng page (Y-m-d H:i:s), dala ng paglipat
    public const AI_SINCE = '__ai_since'; // "Clear AI memory" (JSON: at, chat, reply): ang AI ay nakakakita lang ng mga chat at padala pagkatapos nito

    /** @var array<string, string> */
    private array $values;

    /** @var array<int, array{key: string, from: ?string, to: ?string}> ang mga pagbabago sa takbong ito (para sa Test) */
    public array $changes = [];

    public function __construct(public readonly int $pageId, public readonly int $psid)
    {
        $this->values = DB::table('chatbot_customer_values')->where('page_id', $pageId)->where('psid', $psid)
            ->pluck('value', 'key')->map(fn ($v) => (string) $v)->all();
    }

    public function get(string $key): ?string
    {
        return $this->values[$key] ?? null;
    }

    /** @return array<string, string> ang mga customer field lang (walang run state) */
    public function fields(): array
    {
        return array_filter($this->values, fn ($k) => !str_starts_with((string) $k, '__'), ARRAY_FILTER_USE_KEY);
    }

    public function set(string $key, string $value): void
    {
        $key = str_starts_with($key, '__') ? $key : ChatbotVars::norm($key);
        if ($key === '') return;
        $value = mb_substr($value, 0, 16000); // TEXT: 64 KB kahit 4 byte ang bawat letra
        if (($this->values[$key] ?? null) === $value) return;

        if (!str_starts_with($key, '__')) $this->changes[] = ['key' => $key, 'from' => $this->values[$key] ?? null, 'to' => $value];
        // Bagong paghihintay: walang lumang "hindi naihatid" (ang pumalya ngayon ay itinatakda pagkatapos nito).
        if ($key === self::WAIT) $this->forgetUnsent();
        $this->values[$key] = $value;
        DB::table('chatbot_customer_values')->upsert(
            [['page_id' => $this->pageId, 'psid' => $this->psid, 'key' => $key, 'value' => $value, 'updated_at' => now()]],
            ['page_id', 'psid', 'key'], ['value', 'updated_at'],
        );
    }

    public function clear(string $key): void
    {
        $key = str_starts_with($key, '__') ? $key : ChatbotVars::norm($key);
        if (!array_key_exists($key, $this->values)) return;

        if (!str_starts_with($key, '__')) $this->changes[] = ['key' => $key, 'from' => $this->values[$key], 'to' => null];
        unset($this->values[$key]);
        DB::table('chatbot_customer_values')->where('page_id', $this->pageId)->where('psid', $this->psid)->where('key', $key)->delete();
        // Ang timer ng skip ay kasabay ng __wait: tapos na ang paghihintay (sagot, skip, "clear all fields").
        if ($key === self::WAIT) {
            ChatbotWaits::forget($this->pageId, $this->psid);
            $this->clear(self::TEST_SKIP);
            $this->forgetUnsent();
        }
    }

    /**
     * Ang __wait_unsent ay binubura kahit wala sa nabasa ng takbong ito: ang send_status (SendStatus) ay naisusulat ito
     * habang tumatakbo ang takbo, kaya ang lumang marka ay hindi dapat maiwan para sa susunod na paghihintay.
     */
    private function forgetUnsent(): void
    {
        unset($this->values[self::WAIT_UNSENT]);
        DB::table('chatbot_customer_values')->where('page_id', $this->pageId)->where('psid', $this->psid)->where('key', self::WAIT_UNSENT)->delete();
    }

    /**
     * "Clear all fields": lahat ng customer field at ang paghihintay (__wait); naiiwan ang __last_chat, ang __last_message_at, ang pause ng tao,
     * ang alaala ng AI (ang __ai_since: hindi bumabalik ang nakalimutan na) at ang marka ng hindi maabot (sinabi ng Meta, hindi ng flow).
     */
    public function clearAll(): void
    {
        foreach (array_keys($this->values) as $key) {
            // Ang ad group ng bawat sequence (AdGroups::SEQ_PIN) ay naiiwan din: hindi lumilipat ang sequence sa gitna.
            // Ang mga naisulat ng table steps (TableStep::WRITES, spec 355) ay naiiwan: hindi na nauulit ang sulat ng takbo.
            if (!in_array($key, [self::LAST_CHAT, self::LAST_MESSAGE_AT, self::BOT_PAUSED, self::TEST_HISTORY, self::AI_SINCE, CustomerReach::KEY, TableStep::WRITES], true)
                && !str_starts_with((string) $key, AdGroups::SEQ_PIN)) $this->clear((string) $key);
        }
    }
}
