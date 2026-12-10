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

    /** Writes a file readable by the owner only (0600) in the transfer folder (0700), under umask 0077. */
    public static function writePrivate(string $name, string $bytes): string
    {
        $dir = self::folder();

        return self::writeOwnerOnly($dir . DIRECTORY_SEPARATOR . $name, $bytes);
    }

    /** Writes $bytes to $path (0600; its folder 0700 when this creates it) under umask 0077. */
    public static function writeOwnerOnly(string $path, string $bytes): string
    {
        $old = umask(0077);
        try {
            $dir = dirname($path);
            if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw new \RuntimeException('cannot create the transfer folder');
            if ($dir === self::folder()) @chmod($dir, 0700);
            if (file_put_contents($path, $bytes, LOCK_EX) === false) throw new \RuntimeException('cannot write the file');
            @chmod($path, 0600);
        } finally {
            umask($old);
        }

        return $path;
    }
}
