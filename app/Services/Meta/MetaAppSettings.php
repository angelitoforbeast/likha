<?php

namespace App\Services\Meta;

/**
 * Spec 454: where the server's Meta app values are read from. Until part E this is the env only
 * (config services.meta_app).
 */
final class MetaAppSettings
{
    public const FIELDS = ['app_id', 'app_secret', 'verify_token', 'graph_version', 'login_config_id'];

    /** @return array{app_id: string, app_secret: string, verify_token: string, graph_version: string, login_config_id: string} */
    public static function values(): array
    {
        $out = [];
        foreach (self::FIELDS as $f) $out[$f] = trim((string) config('services.meta_app.' . $f, ''));

        return $out;
    }
}
