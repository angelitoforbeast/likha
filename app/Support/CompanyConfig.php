<?php

namespace App\Support;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * Spec 368 (S-368.F, amendment 368-1): the credentials and settings that differ per company.
 *
 * A company's value lives in app_settings `company.<slug>.config.<config key>` (secrets encrypted with Crypt), or for
 * mail-from in the list fields `company.<slug>.mail_from_address` / `.mail_from_name`. Read order for a company value:
 *   1. the company's row (for the server's default company only when APP_COMPANY_ROWS is on),
 *   2. today's config value, which comes from today's env name (only for the server's default company; for every
 *      company when the key is SHARED),
 *   3. else empty (another company never borrows the default company's credentials), or a FALLBACK key of its own.
 * With no rows (or the switch off) every value is exactly today's.
 *
 * apply() puts a company's values into config() while its work runs (Company::as, queue jobs, a signed-in user's
 * request), so code that reads config('services.openai.key') gets the company's own key without knowing about companies.
 */
final class CompanyConfig
{
    /** config key => [today's env name, secret (stored encrypted)]. */
    public const MOVED = [
        'services.forbeast_site.key' => ['FORBEAST_SITE_KEY', true],
        'services.forbeast_site.secret' => ['FORBEAST_SITE_SECRET', true],
        'order_encode.forbeast.site' => ['FORBEAST_ORDERS_SITE', false],
        'order_encode.forbeast.since' => ['FORBEAST_ORDERS_SINCE', false],
        'services.incepxionbot.site_key' => ['INCEPXIONBOT_SITE_KEY', true],
        'services.incepxionbot.site_secret' => ['INCEPXIONBOT_SITE_SECRET', true],
        'services.incepxionbot.app_id' => ['INCEPXIONBOT_APP_ID', false],
        'services.incepxionbot.key' => ['INCEPXIONBOT_KEY', true],
        'services.gateway.key' => ['GATEWAY_KEY', true],
        'jnt.credentials.api_key' => ['JNT_API_KEY', true],
        'jnt.credentials.secret' => ['JNT_SECRET', true],
        'jnt.credentials.customerid' => ['JNT_CUSTOMERID', false],
        'jnt.credentials.eccompanyid' => ['JNT_ECCOMPANYID', false],
        'jnt.sender.name' => ['JNT_SENDER_NAME', false],
        'jnt.sender.phone' => ['JNT_SENDER_PHONE', false],
        'jnt.sender.mobile' => ['JNT_SENDER_MOBILE', false],
        'jnt.sender.prov' => ['JNT_SENDER_PROV', false],
        'jnt.sender.city' => ['JNT_SENDER_CITY', false],
        'jnt.sender.area' => ['JNT_SENDER_AREA', false],
        'jnt.sender.address' => ['JNT_SENDER_ADDRESS', false],
        'services.jnt.track_sync_auto' => ['JNT_TRACK_SYNC_AUTO', false],
        'jnt.labels.after_booking' => ['JNT_LABEL_AFTER_BOOKING', false],
        'services.telesms.url' => ['TELESMS_URL', false],
        'services.telesms.order_feed_key' => ['TELESMS_ORDER_FEED_KEY', true],
        'telesms.order_feed.since' => ['TELESMS_ORDER_FEED_SINCE', false],
        'services.meta_ads.app_id' => ['META_ADS_APP_ID', false],
        'services.meta_ads.app_secret' => ['META_ADS_APP_SECRET', true],
        'services.meta_ads.config_id' => ['META_ADS_CONFIG_ID', false],
        'services.nexus.url' => ['NEXUS_API_URL', false],
        'services.nexus.token' => ['NEXUS_API_TOKEN', true],
        'services.nexus.history_from' => ['NEXUS_STOCK_HISTORY_FROM', false],
        'services.botcake.inbox_url' => ['BOTCAKE_INBOX_URL', false],
        'services.openai.key' => ['OPENAI_API_KEY', true],
        'services.openai.order_encode_key' => ['ORDER_ENCODE_OPENAI_KEY', true],
        'services.openai.astra_encoder_key' => ['ASTRA_ENCODER_API_KEY', true],
        'mail.from.address' => ['MAIL_FROM_ADDRESS', false],
        'mail.from.name' => ['MAIL_FROM_NAME', false],
    ];

    /** Keys kept in the list fields of the company row (company.<slug>.<field>) instead of company.<slug>.config.<key>. */
    public const FIELD = ['mail.from.address' => 'mail_from_address', 'mail.from.name' => 'mail_from_name'];

    /** Not credentials: a company without its own row uses today's value (a link template, a label setting). */
    public const SHARED = ['services.botcake.inbox_url', 'jnt.labels.after_booking'];

    /** A company without its own row for the key uses its own row of the other key (as config/services.php does with env). */
    public const FALLBACK = [
        'services.openai.order_encode_key' => 'services.openai.key',
        'services.openai.astra_encoder_key' => 'services.openai.key',
    ];

    /**
     * Env names checked against the code and kept in env: one value for the whole server whatever the company. Listed
     * here so the import command and the result say why.
     */
    public const KEPT = [
        'INCEPXIONBOT_WEBHOOK_SECRET' => 'checks inbound gateway webhooks before the page (and so the company) is known',
        'GATEWAY_WEBHOOK_SECRET' => 'checks inbound gateway webhooks before the page (and so the company) is known',
        'GATEWAY_APP_IDS' => 'names the gateway apps of inbound echo webhooks; read before the page is known',
        'BOTCAKE_CHAT_KEY' => 'the shared key Botcake presents on inbound chat calls',
        'STAFF_FEED_KEY' => 'inbound feed key; the caller presents it, no company is known',
        'STAFF_FEED_BOT_USER_IDS' => 'user ids of this server\'s users table, read by the inbound staff feed',
        'RTS_CHECK_KEY' => 'inbound feed key; the caller presents it, no company is known',
        'ANALYST_RTS_KEY' => 'inbound feed key; the caller presents it, no company is known',
        'AUTOMATION_KEY' => 'inbound key of /automation; the caller presents it, no company is known',
        'CHATBOT_EVENTS_KEY' => 'inbound feed key; the caller presents it, no company is known',
        'APP_NAME' => 'makes the cache, session, Redis and Horizon prefixes; the company name is the company.<slug>.name row',
        'APP_KEY' => 'encrypts the company rows themselves; never in the database',
        'APP_URL' => 'the address this server answers on; another company\'s address is its company.<slug>.url row',
    ];

    /** config key => today's value, taken before the first apply() changed it. */
    private static array $base = [];
    /** The company whose values are in config() now; null = today's values. */
    private static ?string $applied = null;
    private static bool $warned = false;

    /**
     * A config value for $co (default: the current company). A key with moved sub-keys (e.g. `jnt.credentials`) returns
     * today's array with each moved sub-key resolved for $co.
     */
    public static function get(string $key, mixed $default = null, ?string $co = null): mixed
    {
        $co ??= Company::current();
        if (isset(self::MOVED[$key])) return self::resolve($key, $co) ?? $default;

        $prefix = $key . '.';
        $subs = array_filter(array_keys(self::MOVED), fn ($k) => str_starts_with($k, $prefix));
        if ($subs === []) return config($key, $default);

        $out = (array) config($key, []);
        foreach ($subs as $k) data_set($out, substr($k, strlen($prefix)), self::resolve($k, $co));

        return $out;
    }

    /** The company's own row for $key (decrypted), else null. The default company's rows count only with the switch on. */
    public static function own(string $key, ?string $co = null): ?string
    {
        $co ??= Company::current();
        if ($co === Company::default() && !config('company.rows')) return null;
        $raw = isset(self::FIELD[$key]) ? (Company::rows()[$co][self::FIELD[$key]] ?? null) : (Company::rows()[$co]['config'][$key] ?? null);
        if ($raw === null || $raw === '') return null;
        if (!(self::MOVED[$key][1] ?? false)) return (string) $raw;
        try {
            return Crypt::decryptString((string) $raw);
        } catch (\Throwable) {
            if (!self::$warned) {
                self::$warned = true;
                Log::error('COMPANY_CONFIG_DECRYPT', ['company' => $co, 'key' => $key]);
            }

            return null;
        }
    }

    /**
     * Puts $co's values into config() (null: today's values back) and returns the company applied before, to restore
     * with apply($before). Nothing happens while today's values are in place and $co is the default company without rows.
     */
    public static function apply(?string $co): ?string
    {
        $before = self::$applied;
        $target = $co === null || $co === Company::default() ? null : $co;
        if ($target === null && !self::defaultHasRows()) {
            if ($before === null) return null;
            foreach (self::$base as $key => $value) config([$key => $value]);
            self::$applied = null;

            return $before;
        }
        $as = $target ?? Company::default();
        foreach (array_keys(self::MOVED) as $key) {
            if (!array_key_exists($key, self::$base)) self::$base[$key] = config($key);
        }
        foreach (array_keys(self::MOVED) as $key) config([$key => self::resolve($key, $as)]);
        self::$applied = $target ?? Company::default();

        return $before;
    }

    /** Tests: forget the taken values (a new app has its own config). */
    public static function reset(): void
    {
        self::$base = [];
        self::$applied = null;
        self::$warned = false;
    }

    /** The value of a moved key for $co, by the read order above. */
    public static function resolve(string $key, string $co): mixed
    {
        $own = self::own($key, $co);
        if ($own !== null) return self::cast($own, self::today($key));
        if ($co === Company::default() || in_array($key, self::SHARED, true)) return self::today($key);
        if (isset(self::FALLBACK[$key])) return self::resolve(self::FALLBACK[$key], $co);

        return null;
    }

    /** Is the key's value a secret (stored encrypted)? */
    public static function secret(string $key): bool
    {
        return (bool) (self::MOVED[$key][1] ?? false);
    }

    /** The row key of a moved config key for $co. */
    public static function rowKey(string $key, string $co): string
    {
        return 'company.' . $co . '.' . (self::FIELD[$key] ?? Company::CONFIG_PREFIX . $key);
    }

    /** Today's value of a moved key (from env through config), even while another company's values are applied. */
    public static function today(string $key): mixed
    {
        return array_key_exists($key, self::$base) ? self::$base[$key] : config($key);
    }

    private static function defaultHasRows(): bool
    {
        if (!config('company.rows')) return false;
        $co = Company::default();
        $row = Company::rows()[$co] ?? [];

        return !empty($row['config']) || isset($row['mail_from_address']) || isset($row['mail_from_name']);
    }

    private static function cast(string $value, mixed $today): mixed
    {
        if (is_bool($today)) return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        if (is_int($today)) return (int) $value;

        return $value;
    }
}
