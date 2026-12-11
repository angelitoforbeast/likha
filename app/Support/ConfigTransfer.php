<?php

namespace App\Support;

/**
 * Spec 371: moves a company's per-company values (CompanyConfig::MOVED) to another server without anyone seeing them.
 *
 * The receiving server makes a key pair (company:transfer-key) in the transfer folder storage/app/company-transfer/
 * (folder 0700, files 0600, never in the database or git, the private key never printed). The sending server seals its
 * values for that public key (libsodium sealed box) into a bundle file (company:export-config); only the receiving server
 * can open it (company:import-config) and writes the rows encrypted with its own app key. Nothing here prints, logs or
 * returns a value to a caller other than the import itself.
 */
final class ConfigTransfer
{
    public const FOLDER = 'app/company-transfer';
    public const KEYPAIR = 'keypair';
    public const PUBLIC = 'public.key';

    public static function folder(): string
    {
        return storage_path(self::FOLDER);
    }

    public static function hasKey(): bool
    {
        return is_file(self::folder() . DIRECTORY_SEPARATOR . self::KEYPAIR);
    }

    /** Makes a new key pair (overwriting any) and returns its public key (raw bytes). */
    public static function makeKey(): string
    {
        $pair = sodium_crypto_box_keypair();
        $public = sodium_crypto_box_publickey($pair);
        self::writePrivate(self::KEYPAIR, base64_encode($pair) . "\n");
        self::writePrivate(self::PUBLIC, base64_encode($public) . "\n");
        sodium_memzero($pair);

        return $public;
    }

    /** The public key of this server's pair (raw bytes), or null when there is none or it is unreadable. */
    public static function publicKey(): ?string
    {
        $pair = self::keypair();
        if ($pair === null) return null;
        $public = sodium_crypto_box_publickey($pair);
        sodium_memzero($pair);

        return $public;
    }

    /** The key pair (raw bytes), or null. Only the import uses it; the caller wipes it. */
    public static function keypair(): ?string
    {
        $path = self::folder() . DIRECTORY_SEPARATOR . self::KEYPAIR;
        if (!is_file($path)) return null;
        $pair = base64_decode(trim((string) file_get_contents($path)), true);

        return is_string($pair) && strlen($pair) === SODIUM_CRYPTO_BOX_KEYPAIRBYTES ? $pair : null;
    }

    /** Deletes every file of the transfer folder (key pair, bundles) and the folder; returns how many files. */
    public static function forget(): int
    {
        $dir = self::folder();
        if (!is_dir($dir)) return 0;
        $count = 0;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            if ($f->isDir()) {
                @rmdir($f->getPathname());
            } elseif (@unlink($f->getPathname())) {
                $count++;
            }
        }
        @rmdir($dir);

        return $count;
    }

    /** The first 16 hex of the sha256 of a raw public key: names the key in output and in the bundle header. */
    public static function fingerprint(string $public): string
    {
        return substr(hash('sha256', $public), 0, 16);
    }

    /** A base64 public key as printed by company:transfer-key, or null when it is not one. */
    public static function parsePublic(?string $text): ?string
    {
        $raw = base64_decode(trim((string) $text), true);

        return is_string($raw) && strlen($raw) === SODIUM_CRYPTO_BOX_PUBLICKEYBYTES ? $raw : null;
    }

    /**
     * The values of $co that this server uses, by CompanyConfig's read order, for the MOVED names only (never APP_KEY):
     * the company's own row (the server's default company only with APP_COMPANY_ROWS on), else for the server's default
     * company today's env value; another company never borrows env. SHARED and FALLBACK values are not exported (the
     * receiving server resolves them itself). Switches are '1'/'0' and empty values are left out, as company:import-env.
     *
     * @return array{values: array<string, string>, source: array<string, string>, unreadable: array<int, string>}
     *   values: config key => value; source: config key => 'row' | 'env'; unreadable: config keys whose secret row
     *   does not decrypt with this server's app key (left out, or env for the default company as the app does)
     */
    public static function effectiveValues(string $co): array
    {
        $out = ['values' => [], 'source' => [], 'unreadable' => []];
        $isDefault = $co === Company::default();
        $rowsCount = !$isDefault || (bool) config('company.rows');
        $row = Company::rows()[$co] ?? [];
        foreach (CompanyConfig::MOVED as $key => [, $secret]) {
            $value = self::text(CompanyConfig::own($key, $co));
            if ($value !== null) {
                $out['values'][$key] = $value;
                $out['source'][$key] = 'row';
                continue;
            }
            $raw = isset(CompanyConfig::FIELD[$key]) ? ($row[CompanyConfig::FIELD[$key]] ?? null) : ($row['config'][$key] ?? null);
            if ($rowsCount && $secret && trim((string) $raw) !== '') $out['unreadable'][] = $key;
            if (!$isDefault) continue;
            $value = self::text(CompanyConfig::today($key));
            if ($value !== null) {
                $out['values'][$key] = $value;
                $out['source'][$key] = 'env';
            }
        }

        return $out;
    }

    /** The value as stored: '1'/'0' for a switch, null when empty (as company:import-env). */
    public static function text(mixed $value): ?string
    {
        if (is_bool($value)) return $value ? '1' : '0';
        if ($value === null || is_array($value) || is_object($value)) return null;
        $s = trim((string) $value);

        return $s === '' ? null : $s;
    }

    public const HEADER = 'company-config-bundle 1';
    public const E_FORMAT = 'The file is not a company config bundle (unknown format); nothing written.';
    public const E_CHANGED = 'The bundle cannot be opened: the file was changed or damaged; nothing written.';

    /**
     * The bundle file for $public (raw public key): three text lines, the header, `recipient <fingerprint>` and the
     * base64 sealed box of {"v":1,"company":..,"made_at":..,"values":{config key: value}}, plus "app_key" (the sending
     * server's app key, amendment 371-1) only when $appKey is given. Only the holder of the private key can open it; any
     * change to the box makes it fail to open.
     *
     * @param array<string, string> $values
     */
    public static function seal(string $co, array $values, string $public, ?string $appKey = null): string
    {
        $payload = ['v' => 1, 'company' => $co, 'made_at' => now()->toIso8601String(), 'values' => $values];
        if ($appKey !== null) $payload['app_key'] = $appKey;
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $payload = null;
        $box = sodium_crypto_box_seal($json, $public);
        sodium_memzero($json);

        return self::HEADER . "\nrecipient " . self::fingerprint($public) . "\n" . base64_encode($box) . "\n";
    }

    /**
     * Opens a bundle with this server's key pair. Throws \UnexpectedValueException with a message that names no value:
     * unknown format, made for another key (the two fingerprints), or changed/damaged.
     *
     * @return array{v: int, company: string, made_at: string, values: array<string, string>, app_key?: string}
     */
    public static function open(string $bundle, string $pair): array
    {
        $lines = preg_split('/\R/', trim($bundle));
        if (count($lines) !== 3 || $lines[0] !== self::HEADER || !preg_match('/^recipient ([0-9a-f]{16})$/', $lines[1], $m)) {
            throw new \UnexpectedValueException(self::E_FORMAT);
        }
        $box = base64_decode($lines[2], true);
        if (!is_string($box) || strlen($box) <= SODIUM_CRYPTO_BOX_SEALBYTES) throw new \UnexpectedValueException(self::E_FORMAT);
        $own = self::fingerprint(sodium_crypto_box_publickey($pair));
        if ($m[1] !== $own) {
            throw new \UnexpectedValueException("The bundle was made for another transfer key (bundle: {$m[1]}, this server: {$own}); nothing written.");
        }
        $json = sodium_crypto_box_seal_open($box, $pair);
        if ($json === false) throw new \UnexpectedValueException(self::E_CHANGED);
        $payload = json_decode($json, true);
        sodium_memzero($json);
        $ok = is_array($payload) && ($payload['v'] ?? null) === 1 && is_string($payload['company'] ?? null)
            && preg_match('/^[a-z0-9_-]+$/', $payload['company']) && is_array($payload['values'] ?? null);
        if ($ok) foreach ($payload['values'] as $k => $v) $ok = $ok && is_string($k) && is_string($v);
        if ($ok && array_key_exists('app_key', $payload)) $ok = is_string($payload['app_key']) && trim($payload['app_key']) !== '';
        if (!$ok) throw new \UnexpectedValueException(self::E_FORMAT);
        $payload['made_at'] = is_string($payload['made_at'] ?? null) ? $payload['made_at'] : '';

        return $payload;
    }

    /** Writes a file readable by the owner only (0600) in the transfer folder (0700), under umask 0077. */
    public static function writePrivate(string $name, string $bytes): string
    {
        $dir = self::folder();

        return self::writeOwnerOnly($dir . DIRECTORY_SEPARATOR . $name, $bytes);
    }

    /**
     * Writes $bytes to $path, owner-only: a new temp file beside it (umask 0077, chmod 0600 checked), then renamed over
     * the target, so an existing file with wider modes is replaced, never written into. The transfer folder is 0700
     * (checked). Throws on any failure; no temp file is left behind.
     */
    public static function writeOwnerOnly(string $path, string $bytes): string
    {
        $old = umask(0077);
        $tmp = null;
        try {
            $dir = dirname($path);
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new \RuntimeException('cannot create the folder');
            if (realpath($dir) === realpath(self::folder()) && !@chmod($dir, 0700)) throw new \RuntimeException('cannot set the transfer folder to 0700');
            if (is_dir($path)) throw new \RuntimeException('a folder is in the way');
            $tmp = $dir . DIRECTORY_SEPARATOR . '.' . basename($path) . '.tmp-' . bin2hex(random_bytes(6));
            if (@file_put_contents($tmp, $bytes, LOCK_EX) === false) throw new \RuntimeException('cannot write the file');
            if (!@chmod($tmp, 0600)) throw new \RuntimeException('cannot set the file to 0600');
            if (!@rename($tmp, $path)) throw new \RuntimeException('cannot move the file into place');
            $tmp = null;
        } finally {
            if ($tmp !== null && is_file($tmp)) @unlink($tmp);
            umask($old);
        }

        return $path;
    }
}
