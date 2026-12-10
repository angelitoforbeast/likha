<?php

namespace Tests\Feature\Jnt;

use Illuminate\Support\Env;

/**
 * Spec 367: reads config/jnt.php again with only the given JNT_* env lines, so a test sees the file's defaults
 * whatever the developer's own env holds. The env is put back afterwards.
 */
final class JntConfigFile
{
    /** The J&T env lines whose defaults decide a site's behaviour (spec 367). */
    public const KEYS = ['JNT_PRINT_QUEUE', 'JNT_LABEL_AFTER_BOOKING'];

    /** @param array<string, string> $env */
    public static function read(array $env): array
    {
        $saved = [];
        foreach (self::KEYS as $key) {
            $saved[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];
            unset($_SERVER[$key], $_ENV[$key]);
            putenv($key);
            if (array_key_exists($key, $env)) {
                $_SERVER[$key] = $_ENV[$key] = $env[$key];
                putenv($key . '=' . $env[$key]);
            }
        }
        Env::disablePutenv();
        Env::enablePutenv(); // a fresh env repository, so nothing read earlier is kept

        try {
            return require base_path('config/jnt.php');
        } finally {
            foreach ($saved as $key => [$server, $envVar, $put]) {
                unset($_SERVER[$key], $_ENV[$key]);
                putenv($key);
                if ($server !== null) {
                    $_SERVER[$key] = $server;
                }
                if ($envVar !== null) {
                    $_ENV[$key] = $envVar;
                }
                if ($put !== false) {
                    putenv($key . '=' . $put);
                }
            }
            Env::disablePutenv();
            Env::enablePutenv();
        }
    }
}
