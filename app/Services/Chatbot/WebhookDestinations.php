<?php

namespace App\Services\Chatbot;

use App\Services\ChatblastSetupCheck;
use App\Services\PageSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The webhook destinations of the flow's Webhook step (spec 321), as rows in page_settings of the reserved page "_all",
 * provider webhooks, the shape of the AI key pool (spec 210), so each change keeps a history row:
 * - d<id>.info: JSON {name, url, format, last4, added_at, deleted};
 * - d<id>.secret: the key, encrypted (is_secret). On delete every secret row of it gets a null value (gone, not hidden).
 * The built-in "telesms" is not stored: it is the TeleSMS order feed of the server settings (env URL and key), read-only.
 * No method here hands a key to the browser: the secret is for the post only.
 */
class WebhookDestinations
{
    public const PAGE = ChatblastSetupCheck::ALL_PAGE;
    public const PROVIDER = 'webhooks';
    public const TELESMS = 'telesms';
    public const FORMATS = ['telesms' => 'TeleSMS order', 'order_json' => 'Order JSON'];
    public const ID = '/^d[a-f0-9]{8}$/';
    public const MAX_NAME = 60;
    public const MAX_KEY = 500;
    public const MAX = 20;

    public function __construct(private PageSettings $settings, private WebhookUrl $urls)
    {
    }

    /** A destination id the step may name (the built-in or a saved one), or '' for anything else. */
    public static function cleanId(mixed $id): string
    {
        return is_string($id) && ($id === self::TELESMS || preg_match(self::ID, $id)) ? $id : '';
    }

    /**
     * The saved destinations that are not deleted, in the order they were added. secret is '' when it cannot be read
     * (the app key changed).
     * @return array<string, array{id: string, name: string, url: string, format: string, last4: string, secret: string, added_at: ?string, builtin: bool}>
     */
    public function all(): array
    {
        $raw = $this->settings->all(\App\Support\Company::allPage(), self::PROVIDER);
        $out = [];
        foreach ($raw as $k => $v) {
            if (!preg_match('/^(d[a-f0-9]{8})\.info$/', $k, $m)) continue;
            $info = json_decode((string) $v, true);
            if (!is_array($info) || !empty($info['deleted'])) continue;
            $id = $m[1];
            $out[$id] = ['id' => $id, 'name' => (string) ($info['name'] ?? ''), 'url' => (string) ($info['url'] ?? ''), 'format' => (string) ($info['format'] ?? 'order_json'),
                'last4' => (string) ($info['last4'] ?? ''), 'secret' => (string) ($raw[$id . '.secret'] ?? ''), 'added_at' => $info['added_at'] ?? null, 'builtin' => false];
        }
        uasort($out, fn ($a, $b) => strcmp((string) $a['added_at'], (string) $b['added_at']));

        return $out;
    }

    /** The built-in TeleSMS (the server settings), shaped like a saved one. */
    public static function telesms(): array
    {
        $key = trim((string) \App\Support\CompanyConfig::get('services.telesms.order_feed_key'));

        return ['id' => self::TELESMS, 'name' => 'TeleSMS', 'url' => trim((string) \App\Support\CompanyConfig::get('services.telesms.url')), 'format' => 'telesms',
            'last4' => $key !== '' ? substr($key, -4) : '', 'secret' => '', 'added_at' => null, 'builtin' => true];
    }

    /** The destination (built-in or saved, not deleted), or null. */
    public function find(string $id): ?array
    {
        if ($id === self::TELESMS) return self::telesms();

        return preg_match(self::ID, $id) ? ($this->all()[$id] ?? null) : null;
    }

    /** For the flow editor: id, name and format label only (no URL, no key). @return array<int, array{id: string, name: string, format: string}> */
    public function forEditor(): array
    {
        $all = Schema::hasTable('page_settings') ? $this->all() : [];

        return array_map(fn ($d) => ['id' => $d['id'], 'name' => $d['name'], 'format' => self::FORMATS[$d['format']] ?? $d['format']], array_values([self::TELESMS => self::telesms()] + $all));
    }

    // ---- The owner's actions (the settings page) ----

    /** @return array{error: ?string, field: ?string, id: ?string} */
    public function add(mixed $name, mixed $url, mixed $format, #[\SensitiveParameter] mixed $key, ?int $userId): array
    {
        if ($e = $this->problems($name, $url, $format, $key, true)) return $e + ['id' => null];
        if (count($this->all()) >= self::MAX) return ['error' => 'There are ' . self::MAX . ' destinations already. Delete one first.', 'field' => 'name', 'id' => null];
        $key = trim((string) $key);
        $id = 'd' . bin2hex(random_bytes(4));
        DB::transaction(function () use ($id, $name, $url, $format, $key, $userId) {
            $this->settings->set(\App\Support\Company::allPage(), self::PROVIDER, $id . '.secret', $key, true, $userId, true);
            $this->write($id, ['name' => trim((string) $name), 'url' => trim((string) $url), 'format' => $format, 'last4' => substr($key, -4), 'added_at' => now()->toIso8601String()], $userId);
        });

        return ['error' => null, 'field' => null, 'id' => $id];
    }

    /** A blank $key keeps the key. @return array{error: ?string, field: ?string} */
    public function update(string $id, mixed $name, mixed $url, mixed $format, #[\SensitiveParameter] mixed $key, ?int $userId): array
    {
        $d = preg_match(self::ID, $id) ? ($this->all()[$id] ?? null) : null;
        if ($d === null) return ['error' => 'This destination is not in the list.', 'field' => 'name'];
        $newKey = is_string($key) && trim($key) !== '';
        if ($e = $this->problems($name, $url, $format, $key, $newKey)) return $e;
        DB::transaction(function () use ($id, $d, $name, $url, $format, $key, $newKey, $userId) {
            if ($newKey) $this->settings->set(\App\Support\Company::allPage(), self::PROVIDER, $id . '.secret', trim($key), true, $userId, true);
            $this->write($id, array_replace($this->info($id), ['name' => trim((string) $name), 'url' => trim((string) $url), 'format' => $format]
                + ($newKey ? ['last4' => substr(trim($key), -4)] : ['last4' => $d['last4']])), $userId);
        });

        return ['error' => null, 'field' => null];
    }

    /** Delete: the info says deleted (history), and the value of every secret row of it (history too) is null. */
    public function delete(string $id, ?int $userId): ?string
    {
        if (!preg_match(self::ID, $id) || !isset($this->all()[$id])) return 'This destination is not in the list.';
        DB::transaction(function () use ($id, $userId) {
            $this->write($id, array_replace($this->info($id), ['deleted' => true, 'deleted_at' => now()->toIso8601String()]), $userId);
            $secret = fn () => $this->settings->pageQuery(\App\Support\Company::allPage())->where('provider', self::PROVIDER)->where('key', $id . '.secret');
            $secret()->where('active', true)->update(['active' => false, 'replaced_at' => now()]
                + ($userId && Schema::hasColumn('page_settings', 'replaced_by') ? ['replaced_by' => $userId] : []));
            $secret()->update(['value' => null, 'updated_at' => now()]);
        });
        PageSettings::forget(\App\Support\Company::allPage());

        return null;
    }

    /** @return array{error: string, field: string}|null */
    private function problems(mixed $name, mixed $url, mixed $format, #[\SensitiveParameter] mixed $key, bool $checkKey): ?array
    {
        if (!is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > self::MAX_NAME || preg_match('/[\x00-\x1F\x7F]/u', $name) || !mb_check_encoding($name, 'UTF-8')) {
            return ['error' => 'Name: one line, 1 to ' . self::MAX_NAME . ' characters.', 'field' => 'name'];
        }
        if (!is_string($format) || !isset(self::FORMATS[$format])) return ['error' => 'Pick a format: TeleSMS order or Order JSON.', 'field' => 'format'];
        if ($checkKey && ($e = self::keyError($key))) return ['error' => $e, 'field' => 'key'];
        if (!is_string($url) || ($e = $this->urls->problem($url)) !== null) return ['error' => $e ?? 'Only an https:// link is allowed.', 'field' => 'url'];

        return null;
    }

    public static function keyError(#[\SensitiveParameter] mixed $key): ?string
    {
        if (!is_string($key) || trim($key) === '') return 'Paste the key.';
        $key = trim($key);
        if (preg_match('/\s/', $key)) return 'Paste one key on one line, with no spaces.';
        if (strlen($key) > self::MAX_KEY) return 'The key is too long (' . self::MAX_KEY . ' characters at most).';
        if (preg_match('/[^\x21-\x7E]/', $key)) return 'The key has characters that a key cannot have.';
        if (strlen($key) < 8) return 'This is too short to be a key.';

        return null;
    }

    private function info(string $id): array
    {
        return (array) json_decode((string) $this->settings->get(\App\Support\Company::allPage(), self::PROVIDER, $id . '.info'), true);
    }

    private function write(string $id, array $value, ?int $userId): void
    {
        $this->settings->set(\App\Support\Company::allPage(), self::PROVIDER, $id . '.info', json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), false, $userId, true);
    }
}
