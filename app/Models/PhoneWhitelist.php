<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PhoneWhitelist extends Model
{
    use HasFactory;

    protected $table = 'phone_whitelist';

    protected $fillable = [
        'phone_number',
        'reason',
        'host_scope',
        'created_by',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * All whitelisted phone numbers of a company (a slug of the company list) as a flat array (spec 368).
     */
    public static function phonesFor(string $company): array
    {
        $scope = FeeSetting::scopeOf($company);

        return static::where('host_scope', $scope)
            ->pluck('phone_number')
            ->map(fn($p) => trim($p))
            ->filter(fn($p) => $p !== '')
            ->values()
            ->all();
    }

    /** @deprecated Spec 368: use phonesFor(); kept for one release. */
    public static function phonesForHost(string $host): array
    {
        return self::phonesFor($host);
    }
}
