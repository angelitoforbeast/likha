<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Support\Company;

class FeeSetting extends Model
{
    use HasFactory;

    protected $table = 'fee_settings';

    protected $fillable = [
        'setting_key',
        'setting_value',
        'effective_date',
        'description',
        'host_scope',
    ];

    protected $casts = [
        'setting_value'  => 'decimal:6',
        'effective_date' => 'date',
    ];

    /**
     * Get the effective rate for a given key, company (a slug of the company list) and date.
     * Returns the setting with the latest effective_date <= $date.
     */
    public static function getRate(string $key, string $company, string $date): ?float
    {
        $scope = self::scopeOf($company);

        $setting = static::where('setting_key', $key)
            ->where('host_scope', $scope)
            ->where('effective_date', '<=', $date)
            ->orderByDesc('effective_date')
            ->first();

        return $setting ? (float) $setting->setting_value : null;
    }

    /**
     * Get all settings of a company, ordered by key and effective date.
     */
    public static function forCompany(string $company)
    {
        $scope = self::scopeOf($company);

        return static::where('host_scope', $scope)
            ->orderBy('setting_key')
            ->orderByDesc('effective_date')
            ->get();
    }

    /** @deprecated Spec 368: use forCompany(); kept for one release. */
    public static function forHost(string $host)
    {
        return self::forCompany($host);
    }

    /** Spec 368: the host_scope of a company token or of a company's own host (Company::host); else the default company. */
    public static function scopeOf(string $company): string
    {
        return Company::ofHost($company);
    }
}
