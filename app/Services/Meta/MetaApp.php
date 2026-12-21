<?php

namespace App\Services\Meta;

/**
 * Spec 454: the server's one Meta app (not per company): every company on this server connects its pages through it.
 * Its values come from config services.meta_app (META_APP_ID, META_APP_SECRET, META_VERIFY_TOKEN, META_GRAPH_VERSION,
 * META_LOGIN_CONFIG_ID); part E's platform screen stores the same values in app_settings rows that win over the env
 * (MetaAppSettings). The app is "configured" only with a valid app id and a secret: without them nothing uses Meta, the
 * webhook answers 403 and no page is a meta page (ChatbotProvider::name). The secret and verify token never show in a dump.
 */
final class MetaApp implements \JsonSerializable
{
    public const DEFAULT_VERSION = 'v26.0';

    /** What the page-connect dialog asks for when the app has no Facebook Login for Business configuration. */
    public const CONNECT_SCOPES = 'pages_show_list,pages_messaging,pages_manage_metadata,pages_read_engagement,pages_manage_engagement,business_management';

    public function __construct(
        public readonly string $appId,
        #[\SensitiveParameter] public readonly string $secret,
        #[\SensitiveParameter] public readonly string $verifyToken,
        public readonly string $graphVersion,
        public readonly string $loginConfigId,
    ) {
    }

    /** Container key of the memo: one per app instance (a new app, e.g. each test, starts with none). */
    private const MEMO = 'meta.app.current';

    /** How long the app read is kept in a long-lived process (a queue worker), seconds. */
    private const MEMO_SECONDS = 5.0;

    /**
     * The app as it is now: the saved rows (part E), else the env. Kept 5 s per process (echoes, menus and every send read
     * it), so a busy worker makes no settings read per call; a save on the screen forgets it at once (forget()).
     */
    public static function current(): self
    {
        $c = app();
        if ($c->bound(self::MEMO)) {
            [$at, $app] = $c->make(self::MEMO);
            if (microtime(true) - $at < self::MEMO_SECONDS) return $app;
        }
        $v = MetaAppSettings::values();
        $app = new self(trim($v['app_id']), trim($v['app_secret']), trim($v['verify_token']), self::version($v['graph_version']), trim($v['login_config_id']));
        $c->instance(self::MEMO, [microtime(true), $app]);

        return $app;
    }

    /** Forgets the kept app read (after a save, or a test changing the config). */
    public static function forget(): void
    {
        app()->forgetInstance(self::MEMO);
    }

    /** Is the server's Meta app set up (a valid app id and a secret)? */
    public static function on(): bool
    {
        return self::current()->configured();
    }

    public function configured(): bool
    {
        return MetaId::isValid($this->appId) && $this->secret !== '';
    }

    /** A Graph version as v<major>.<minor>; anything else is the default. */
    public static function version(mixed $v): string
    {
        $v = trim((string) $v);

        return preg_match('/\Av\d{1,3}\.\d{1,2}\z/', $v) === 1 ? $v : self::DEFAULT_VERSION;
    }

    /** The token of the app itself, for the calls Meta authorises with it (debug_token). */
    public function appToken(): string
    {
        return $this->appId . '|' . $this->secret;
    }

    public function __debugInfo(): array
    {
        return ['appId' => $this->appId, 'graphVersion' => $this->graphVersion, 'configured' => $this->configured()];
    }

    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }
}
