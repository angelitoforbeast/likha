<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AppSetting extends Model
{
    protected $table = 'app_settings';
    protected $fillable = ['key', 'value'];

    /** Spec 368: a user's company row (company.user.<id>) changes the company map. */
    protected static function booted(): void
    {
        $company = function (self $s) {
            if (str_starts_with((string) $s->key, \App\Support\Company::USER_PREFIX)) \App\Support\Company::flush();
        };
        static::saved($company);
        static::deleted($company);
        // Spec 368c: a user is tagged only with a company active on this server (Company::guardTag).
        static::saving(function (self $s) {
            if (str_starts_with((string) $s->key, \App\Support\Company::USER_PREFIX)) \App\Support\Company::guardTag((string) $s->value);
        });
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $row = static::where('key', \App\Support\CompanySetting::readKey($key))->first(); // spec 368: per-company keys
        return $row ? $row->value : $default;
    }

    public static function set(string $key, mixed $value): void
    {
        static::updateOrCreate(['key' => \App\Support\CompanySetting::writeKey($key)], ['value' => (string) $value]);
    }
}
