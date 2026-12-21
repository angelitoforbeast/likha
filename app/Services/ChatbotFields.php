<?php

namespace App\Services;

use App\Models\PageSetting;
use App\Services\Chatbot\AdGroups;
use App\Services\Chatbot\ShopDetails;
use App\Support\Company;
use App\Support\CompanySetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ang mga botfield ng /chatbot: bawat isa ay key sa page_settings (provider chatbot), isang row kada page. Ang mga column
 * ay ang mga default (ayon sa sheet ng owner, sa ganitong ayos), ang idinagdag sa "+ Column" (app_settings, para lumabas
 * kahit wala pang value), at ang anumang key na gamit na sa provider chatbot. Ang ACTIVE (key active) ay sa switch lang.
 */
class ChatbotFields
{
    public const PROVIDER = 'chatbot';
    public const RESERVED = ['active', 'flow_id', 'mock_ai', 'mock_ai_latency_ms', 'provider', 'gateway', 'gateway_app', 'auto_switch',
        'ai_provider', 'ai_fallback', 'ai_local_model', 'ai_local_timeout', 'ai_local_concurrency', 'ai_breaker_failures', 'ai_breaker_seconds', 'ai_local_reasoning_effort', 'page_type']; // flow_id: ang flow na pinili sa dropdown (id), system lang; mock_ai: pekeng AI ng stress-test page (CLI lang); provider: ang select na Botcake / Forbeast Gateway; gateway: aling gateway (forbeast / incepxionbot, Gateways); gateway_app: ang address ng forbeast gateway (Gateways::routes); auto_switch: ang talaan ng kusang lipat (ForbeastWatch); ai_*: ang AI ng page at ng site (ChatbotAiSettings); page_type: Orders o Appointments (spec 424, PageType)
    public const ADDED_SETTING = 'chatbot.columns'; // app_settings: JSON {key: label}
    public const MAX_VALUE = 50000; // letra: ang mahahabang AI prompt (hal. 14,113)
    public const MAX_BYTES = 60000; // ang TEXT ng MySQL ay 65,535 bytes: ang ñ at emoji ay 2-4 bytes, kaya may sariling check (hindi pinuputol)
    /**
     * Amendment 421-4: the Generate inputs of /chatbot/pages (spec 421). Editor fields only: a key in use is never a grid
     * or Sheets column, so pasted Sheets columns never shift. A column a company added itself with "+ Column" (e.g.
     * Promo) stays its column, as before.
     */
    public const INPUT_KEYS = ['product_name', 'selling_points', 'who_buys', 'product_photos', 'promo', 'gen_inputs', ...self::APPOINTMENT_INPUTS];
    /**
     * Spec 424: the Generate inputs of an Appointments page (editor fields only, like INPUT_KEYS). Amendment 424-1: under the
     * reserved prefix GEN_PREFIX, which no "+ Column" name can make (add() refuses it), so a company's own column (e.g.
     * "Business Name" = business_name) never meets them.
     */
    public const GEN_PREFIX = 'gen_';
    public const APPOINTMENT_INPUTS = ['gen_business_name', 'gen_business_services', 'gen_business_location', 'gen_business_hours'];
    /** Spec 424: what each field is used for (the page type), Orders, Appointments or Both (every other built-in field). */
    public const ORDERS_ONLY = ['price', 'quantity', 'item_name_in_jnt_dashboard', 'shop_details', 'product_name', 'who_buys', 'promo', 'gen_inputs'];
    public const USED_FOR = ['orders' => 'Orders', 'appointments' => 'Appointments', 'both' => 'Both'];
    /**
     * Spec 424: app_settings JSON {key: orders|appointments} of the columns added with "+ Column" (absent: both).
     * Amendment 424-1: each company its own row, company.<co>.chatbot.columns_used_for (CompanySetting::companyKey); the
     * plain key is never written or read.
     */
    public const USED_FOR_SETTING = 'chatbot.columns_used_for';
    public const MAX_ADDED = 200; // hanggang ilang column ang maidadagdag sa "+ Column" (walang tanggalan sa screen)
    public const LABELS_CACHE = 'chatbot-fields:labels';
    public const LABELS_SECONDS = 60;
    /** Ang simula ng kopya ng mga value (Copy sa /chatbot/pages, spec 343), gaya ng COPY_MARK ng chatbot-paste.js: hindi kailanman value. */
    public const COPY_MARKER = '[[CHATBOT-VALUES-COPY]]';
    /**
     * Ang espasyo at di-nakikitang character (hex, mula-hanggang): separator, control at format character, combining mark
     * (kasama ang variation selector), at ang blankong letra ng Hangul. Nakapirming listahan (Unicode 17), hindi \p{…}:
     * iba-iba ang Unicode ng PHP at ng bawat browser. Pareho ito ng INVISIBLE ng chatbot-paste.js.
     */
    public const INVISIBLE = '0-20 7f-a0 ad 300-36f 483-489 591-5bd 5bf 5c1-5c2 5c4-5c5 5c7 600-605 610-61a 61c 64b-65f 670 6d6-6dd 6df-6e4 6e7-6e8 6ea-6ed 70f 711 730-74a 7a6-7b0 7eb-7f3 7fd 816-819 81b-823 825-827 829-82d 859-85b 890-891 897-89f 8ca-903 93a-93c 93e-94f 951-957 962-963 981-983 9bc 9be-9c4 9c7-9c8 9cb-9cd 9d7 9e2-9e3 9fe a01-a03 a3c a3e-a42 a47-a48 a4b-a4d a51 a70-a71 a75 a81-a83 abc abe-ac5 ac7-ac9 acb-acd ae2-ae3 afa-aff b01-b03 b3c b3e-b44 b47-b48 b4b-b4d b55-b57 b62-b63 b82 bbe-bc2 bc6-bc8 bca-bcd bd7 c00-c04 c3c c3e-c44 c46-c48 c4a-c4d c55-c56 c62-c63 c81-c83 cbc cbe-cc4 cc6-cc8 cca-ccd cd5-cd6 ce2-ce3 cf3 d00-d03 d3b-d3c d3e-d44 d46-d48 d4a-d4d d57 d62-d63 d81-d83 dca dcf-dd4 dd6 dd8-ddf df2-df3 e31 e34-e3a e47-e4e eb1 eb4-ebc ec8-ece f18-f19 f35 f37 f39 f3e-f3f f71-f84 f86-f87 f8d-f97 f99-fbc fc6 102b-103e 1056-1059 105e-1060 1062-1064 1067-106d 1071-1074 1082-108d 108f 109a-109d 115f-1160 135d-135f 1680 1712-1715 1732-1734 1752-1753 1772-1773 17b4-17d3 17dd 180b-180f 1885-1886 18a9 1920-192b 1930-193b 1a17-1a1b 1a55-1a5e 1a60-1a7c 1a7f 1ab0-1add 1ae0-1aeb 1b00-1b04 1b34-1b44 1b6b-1b73 1b80-1b82 1ba1-1bad 1be6-1bf3 1c24-1c37 1cd0-1cd2 1cd4-1ce8 1ced 1cf4 1cf7-1cf9 1dc0-1dff 2000-200f 2028-202f 205f-2064 2066-206f 20d0-20f0 2cef-2cf1 2d7f 2de0-2dff 3000 302a-302f 3099-309a 3164 a66f-a672 a674-a67d a69e-a69f a6f0-a6f1 a802 a806 a80b a823-a827 a82c a880-a881 a8b4-a8c5 a8e0-a8f1 a8ff a926-a92d a947-a953 a980-a983 a9b3-a9c0 a9e5 aa29-aa36 aa43 aa4c-aa4d aa7b-aa7d aab0 aab2-aab4 aab7-aab8 aabe-aabf aac1 aaeb-aaef aaf5-aaf6 abe3-abea abec-abed fb1e fe00-fe0f fe20-fe2f feff ffa0 fff9-fffb 101fd 102e0 10376-1037a 10a01-10a03 10a05-10a06 10a0c-10a0f 10a38-10a3a 10a3f 10ae5-10ae6 10d24-10d27 10d69-10d6d 10eab-10eac 10efa-10eff 10f46-10f50 10f82-10f85 11000-11002 11038-11046 11070 11073-11074 1107f-11082 110b0-110ba 110bd 110c2 110cd 11100-11102 11127-11134 11145-11146 11173 11180-11182 111b3-111c0 111c9-111cc 111ce-111cf 1122c-11237 1123e 11241 112df-112ea 11300-11303 1133b-1133c 1133e-11344 11347-11348 1134b-1134d 11357 11362-11363 11366-1136c 11370-11374 113b8-113c0 113c2 113c5 113c7-113ca 113cc-113d0 113d2 113e1-113e2 11435-11446 1145e 114b0-114c3 115af-115b5 115b8-115c0 115dc-115dd 11630-11640 116ab-116b7 1171d-1172b 1182c-1183a 11930-11935 11937-11938 1193b-1193e 11940 11942-11943 119d1-119d7 119da-119e0 119e4 11a01-11a0a 11a33-11a39 11a3b-11a3e 11a47 11a51-11a5b 11a8a-11a99 11b60-11b67 11c2f-11c36 11c38-11c3f 11c92-11ca7 11ca9-11cb6 11d31-11d36 11d3a 11d3c-11d3d 11d3f-11d45 11d47 11d8a-11d8e 11d90-11d91 11d93-11d97 11ef3-11ef6 11f00-11f01 11f03 11f34-11f3a 11f3e-11f42 11f5a 13430-13440 13447-13455 1611e-1612f 16af0-16af4 16b30-16b36 16f4f 16f51-16f87 16f8f-16f92 16fe4 16ff0-16ff1 1bc9d-1bc9e 1bca0-1bca3 1cf00-1cf2d 1cf30-1cf46 1d165-1d169 1d16d-1d182 1d185-1d18b 1d1aa-1d1ad 1d242-1d244 1da00-1da36 1da3b-1da6c 1da75 1da84 1da9b-1da9f 1daa1-1daaf 1e000-1e006 1e008-1e018 1e01b-1e021 1e023-1e024 1e026-1e02a 1e08f 1e130-1e136 1e2ae 1e2ec-1e2ef 1e4ec-1e4ef 1e5ee-1e5ef 1e6e3 1e6e6 1e6ee-1e6ef 1e6f5 1e8d0-1e8d6 1e944-1e94a e0001 e0020-e007f e0100-e01ef';
    public const COPY_ERROR = 'This is a copy of page or ad group values. Paste it in the paste box at the top of the Edit window.';

    /** @return array<string, string> key => label, sa ayos ng sheet */
    public static function defaults(): array
    {
        $cols = [
            'flow' => 'FLOW', 'price' => 'PRICE', 'quantity' => 'QUANTITY', 'item_name_in_jnt_dashboard' => 'ITEM NAME IN JNT DASHBOARD',
            'main_flow' => 'Main Flow', 'main_flow_2' => 'Main Flow 2', 'fill_up_form' => 'Fill-Up Form', 'loop_3_form' => 'Loop 3 Form',
            'prompt_1' => 'Prompt 1', 'prompt_2' => 'Prompt 2', 'prompt_3' => 'Prompt 3', 'picture' => 'PICTURE',
        ];
        // Magkatabi ang larawan at text ng bawat step (larawan muna, gaya ng padala): Seq Img 1, Seq 1, Seq Img 2, …
        for ($i = 1; $i <= 20; $i++) {
            $cols['seq_img_' . $i] = 'Seq Img ' . $i;
            $cols['seq_' . $i] = 'Seq ' . $i;
        }
        // Ang After Order Sequence (nagsisimula kapag na-upload ang order): larawan muna, gaya ng Seq.
        for ($i = 1; $i <= 4; $i++) {
            $cols['after_order_img_' . $i] = 'After Order Img ' . $i;
            $cols['after_order_' . $i] = 'After Order ' . $i;
        }
        // Ang sagot sa comment (page na nasa Forbeast): ang public reply (isa sa mga may laman, random) at ang isang private message.
        for ($i = 1; $i <= 3; $i++) $cols['comment_reply_' . $i] = 'Comment Reply ' . $i;
        $cols['comment_pm'] = 'Comment PM';

        return $cols;
    }

    /** 'image' (URL na may preview), 'long' (modal na editor), o 'text'. */
    public static function kind(string $key): string
    {
        if ($key === 'flow') return 'flow'; // dropdown ng mga flow (/chatbot)
        if ($key === 'shop_details') return 'auto'; // binubuo mula sa ITEM NAME IN JNT DASHBOARD, PRICE at QUANTITY: basa lang
        if ($key === 'picture' || preg_match('/^(seq|after_order)_img_\d+$/', $key)) return 'image';
        if (preg_match('/^(prompt|seq|after_order|comment_reply)_\d+$/', $key) || $key === 'comment_pm') return 'long';

        return 'text';
    }

    /**
     * Ang mali sa value ng isang botfield (haba, bytes, link ng larawan), o null. Iisa para sa /chatbot (cell, paste,
     * restore) at sa page values API. $schemes: ang tinatanggap na simula ng link ng larawan.
     */
    public static function valueError(string $key, string $value, array $schemes = ['http', 'https']): ?string
    {
        if ($key === ShopDetails::KEY) return ShopDetails::READ_ONLY;
        if (self::isCopy($value)) return self::COPY_ERROR;
        if (mb_strlen($value) > self::MAX_VALUE) return 'At most ' . self::MAX_VALUE . ' characters.';
        if (strlen($value) > self::MAX_BYTES) return 'Too long: at most ' . self::MAX_BYTES . ' bytes. Accented letters and emoji take 2 to 4 bytes each.';
        if ($value !== '' && self::kind($key) === 'image' && !(filter_var($value, FILTER_VALIDATE_URL) && in_array(strtolower((string) parse_url($value, PHP_URL_SCHEME)), $schemes, true))) {
            return 'Use an image link that starts with ' . implode(' or ', array_map(fn ($s) => $s . '://', $schemes)) . '.';
        }

        return null;
    }

    /**
     * Kopya ba ang value (gaya ng isCopy ng chatbot-paste.js): nasa simula ang marka, o sinusundan ito ng "{" saanman;
     * hindi binibilang ang di-nakikita (INVISIBLE) at ang sirang byte sa unahan o sa pagitan. Ang nabanggit lang ang marka
     * ay hindi kopya. Bawat bahagi ng value ay isang beses lang binabasa.
     */
    public static function isCopy(string $value): bool
    {
        if (!str_contains($value, self::COPY_MARKER)) return false;
        $parts = explode(self::COPY_MARKER, $value);
        if (self::unseen($parts[0])) return true;
        foreach (array_slice($parts, 1) as $part) {
            $at = strpos($part, '{');
            if ($at !== false && self::unseen(substr($part, 0, $at))) return true;
        }

        return false;
    }

    /** Walang nakikitang character sa text. Ang sirang byte ay inaalis muna; ang pumalyang regex ay parang walang nakikita. */
    private static function unseen(string $text): bool
    {
        if ($text === '') return true;
        static $visible = null;
        $visible ??= '/[^' . preg_replace(['/[0-9a-f]+/', '/ /'], ['\x{$0}', ''], self::INVISIBLE) . ']/u';
        $before = mb_substitute_character();
        mb_substitute_character('none');
        $clean = mb_scrub($text, 'UTF-8');
        mb_substitute_character($before);

        return preg_match($visible, $clean) !== 1;
    }

    /**
     * Nakokopya ba ang field (spec 343): naitatakda ng page at ng ad group (AdGroups::isValueKey), at hindi sulat ng system
     * ayon sa mga listahang mayroon na (RESERVED at PageSettings), hindi ayon sa hula sa pangalan.
     */
    public static function isCopyable(string $key): bool
    {
        return AdGroups::isValueKey($key) && !in_array($key, self::RESERVED, true)
            && !PageSettings::isSystemKey(self::PROVIDER . '.' . $key) && !PageSettings::keyLike(self::PROVIDER, $key);
    }

    /** Ang key ng isang pangalan ng column: maliliit na titik, numero at _ ("Promo Text!" => promo_text). */
    public static function keyOf(string $name): string
    {
        return mb_substr(trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($name)), '_'), 0, 100);
    }

    /** @return array<int, array{key: string, label: string, kind: string}> */
    public function columns(): array
    {
        $labels = self::defaults() + $this->added();
        // Isang beses lang sa loob ng PageSettings::snapshot() (ang listahan ng /chatbot/data), hanggang may sumulat (spec 337).
        $inUse = app(PageSettings::class)->once('chatbot-fields:in-use', fn () => PageSetting::where('provider', self::PROVIDER)->where('active', true)->distinct()->pluck('key'));
        // Amendment 421-4: in the keys' own order (never the order the database returns them in), without the Generate inputs.
        $inUse = collect($inUse)->map(fn ($k) => (string) $k)->sort(SORT_STRING)->values();
        foreach ($inUse as $key) {
            // Spec 421: a key only the system writes (problem_ack.<hash>, restricted_until, …) is never a column.
            if (!in_array($key, self::RESERVED, true) && !in_array($key, self::INPUT_KEYS, true) && !PageSettings::isSystemKey(self::PROVIDER . '.' . $key)) $labels[$key] ??= $key === ShopDetails::KEY ? ShopDetails::LABEL : ucwords(str_replace('_', ' ', $key));
        }
        // Ang SHOP DETAILS ay laging column (binubuo, Chatbot\ShopDetails), sa dati nitong puwesto (o sa dulo): ang paste ng sheet ay hindi naurong.
        $labels[ShopDetails::KEY] ??= ShopDetails::LABEL;

        $out = [];
        foreach ($labels as $key => $label) $out[] = ['key' => (string) $key, 'label' => $label, 'kind' => self::kind((string) $key)];

        return $out;
    }

    /**
     * key => label ng bawat column, para sa takbo ng bot (ChatbotPage::botfields). Naka-cache nang LABELS_SECONDS: ang
     * columns() ay binabasa ang lahat ng chatbot setting ng lahat ng page, at sa 50–100 chat/s iyon ang pinakamabigat na
     * query ng bawat takbo. Ang "+ Column" (add) ay binubura ang cache, kaya agad na may label ang bagong column.
     * @return array<string, string>
     */
    public function labels(): array
    {
        return Cache::remember(self::LABELS_CACHE, self::LABELS_SECONDS, fn () => array_column($this->columns(), 'label', 'key'));
    }

    public function isColumn(string $key): bool
    {
        return in_array($key, array_column($this->columns(), 'key'), true);
    }

    /**
     * Bagong column para sa lahat ng page. Ang dati nang column (default man o idinagdag) ay ibinabalik lang.
     * @return array{key: string, label: string}|null null = walang magagamit na pangalan, nakalaan (ACTIVE), o puno na (MAX_ADDED)
     */
    public function add(string $name, ?string $usedFor = null): ?array
    {
        // Spec 424: what the column is used for (orders, appointments, both); a new column without one is for both.
        if ($usedFor !== null && !isset(self::USED_FOR[$usedFor])) return null;
        $label = trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N} \-]/u', '', $name)));
        $key = self::keyOf($label);
        if ($key === '' || in_array($key, self::RESERVED, true) || str_starts_with($key, self::GEN_PREFIX) || PageSettings::keyLike(self::PROVIDER, $key)) return null;

        $existing = collect($this->columns())->firstWhere('key', $key);
        if ($existing) {
            // Amendment 424-1: a name typed again is the same column, unchanged; its Used for changes only with
            // changeUsedFor() (the explicit change of the set-up roles).
            return ['key' => $key, 'label' => $existing['label'], 'used_for' => $this->usedFor($key), 'exists' => true];
        }

        // Naka-lock ang row habang binabasa at isinusulat, para hindi mawala ang isa sa dalawang sabay na dagdag.
        $col = DB::transaction(function () use ($key, $label) {
            if (!DB::table('app_settings')->where('key', self::ADDED_SETTING)->exists()) {
                DB::table('app_settings')->insertOrIgnore(['key' => self::ADDED_SETTING, 'value' => '{}', 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('app_settings')->where('key', self::ADDED_SETTING)->lockForUpdate()->first();
            $added = $this->added();
            if (isset($added[$key])) return ['key' => $key, 'label' => $added[$key], 'exists' => true];
            if (count($added) >= self::MAX_ADDED) return null;

            $added[$key] = mb_substr($label, 0, 100);
            DB::table('app_settings')->where('key', self::ADDED_SETTING)->update(['value' => json_encode($added), 'updated_at' => now()]);

            return ['key' => $key, 'label' => $added[$key]];
        });
        Cache::forget(self::LABELS_CACHE); // pagkatapos ng commit; ang takbong nagbasa bago nito ay maaaring magbalik ng luma hanggang LABELS_SECONDS
        if ($col !== null && empty($col['exists']) && ($usedFor ?? 'both') !== 'both') $this->setUsedFor($col['key'], $usedFor);

        return $col === null ? null : $col + ['used_for' => $this->usedFor($col['key'])];
    }

    /**
     * Spec 424: what a field is used for: orders, appointments or both. The Generate inputs of an Appointments page
     * (APPOINTMENT_INPUTS); the built-in columns by their kind (ORDERS_ONLY); a column the company added with "+ Column" by
     * the company's own choice (amendment 424-1: never by a name match, so a company's "Promo" stays Both); any other key
     * by ORDERS_ONLY (the Orders Generate inputs), else both. $map: usedForMap() when read once for many keys.
     */
    public function usedFor(string $key, ?array $map = null): string
    {
        if (in_array($key, self::APPOINTMENT_INPUTS, true)) return 'appointments';
        if (isset(self::defaults()[$key])) return in_array($key, self::ORDERS_ONLY, true) ? 'orders' : 'both';
        $map ??= $this->usedForMap();
        if (isset($map[$key])) return $map[$key];

        return in_array($key, self::ORDERS_ONLY, true) ? 'orders' : 'both';
    }

    /** Spec 424: a field of $key is shown and generated on a page of $type (orders / appointments). */
    public function isFor(string $key, string $type, ?array $map = null): bool
    {
        $u = $this->usedFor($key, $map);

        return $u === 'both' || $u === $type;
    }

    /**
     * Amendment 424-1: key => orders|appointments|both of every column added with "+ Column", as the current company set
     * them (its own row; none = both). Read once per request and company.
     * @return array<string, string>
     */
    public function usedForMap(): array
    {
        $co = Company::current();

        return app(PageSettings::class)->once('chatbot-fields:used-for:' . $co, function () use ($co) {
            if (!Schema::hasTable('app_settings')) return [];
            $json = json_decode((string) DB::table('app_settings')->where('key', CompanySetting::companyKey(self::USED_FOR_SETTING, $co))->value('value'), true);
            $own = is_array($json) ? $json : [];
            $out = [];
            foreach (array_keys($this->added()) as $key) $out[$key] = in_array($own[$key] ?? null, ['orders', 'appointments'], true) ? $own[$key] : 'both';

            return $out;
        });
    }

    /**
     * Amendment 424-1: the explicit change of what an added column is used for, for the current company only (the caller
     * checks the set-up roles). A built-in field, or a key that is no added column: null, nothing changed.
     * @return array{key: string, label: string, used_for: string}|null
     */
    public function changeUsedFor(string $name, string $usedFor): ?array
    {
        if (!isset(self::USED_FOR[$usedFor])) return null;
        $key = self::keyOf(trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N} \-]/u', '', $name))));
        $added = $this->added();
        if ($key === '' || !isset($added[$key]) || isset(self::defaults()[$key])) return null;
        $this->setUsedFor($key, $usedFor);

        return ['key' => $key, 'label' => $added[$key], 'used_for' => $this->usedFor($key)];
    }

    /** Spec 424: sets what an added column is used for, in the current company's own row. */
    private function setUsedFor(string $key, string $usedFor): void
    {
        $rowKey = CompanySetting::companyKey(self::USED_FOR_SETTING);
        DB::transaction(function () use ($key, $usedFor, $rowKey) {
            if (!DB::table('app_settings')->where('key', $rowKey)->exists()) {
                DB::table('app_settings')->insertOrIgnore(['key' => $rowKey, 'value' => '{}', 'created_at' => now(), 'updated_at' => now()]);
            }
            $row = DB::table('app_settings')->where('key', $rowKey)->lockForUpdate()->first();
            $map = json_decode((string) ($row->value ?? '{}'), true);
            $map = is_array($map) ? $map : [];
            if ($usedFor === 'both') unset($map[$key]); else $map[$key] = $usedFor;
            DB::table('app_settings')->where('key', $rowKey)->update(['value' => json_encode((object) $map), 'updated_at' => now()]);
        });
    }
    /** @return array<string, string> */
    private function added(): array
    {
        if (!Schema::hasTable('app_settings')) return [];
        $json = json_decode((string) DB::table('app_settings')->where('key', self::ADDED_SETTING)->value('value'), true);

        return is_array($json) ? array_filter($json, fn ($l, $k) => is_string($l) && is_string($k) && self::keyOf($k) === $k, ARRAY_FILTER_USE_BOTH) : [];
    }
}
