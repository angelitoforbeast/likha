<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FinanceCategory extends Model
{
    use HasFactory;

    protected $table = 'finance_categories';

    protected $fillable = [
        'name',
        'type',
        'is_system',
        'host_scope',
    ];

    protected $casts = [
        'is_system' => 'boolean',
    ];

    public function transactions()
    {
        return $this->hasMany(FinanceTransaction::class, 'category_id');
    }

    /** Spec 368: the categories of a company (a slug of the company list). */
    public static function forCompany(string $company)
    {
        $scope = FeeSetting::scopeOf($company);
        return static::where('host_scope', $scope)->orderBy('type')->orderBy('name')->get();
    }

    /** @deprecated Spec 368: use forCompany(); kept for one release. */
    public static function forHost(string $host)
    {
        return self::forCompany($host);
    }
}
