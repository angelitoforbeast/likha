<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AllowedIp extends Model
{
    protected $fillable = ['ip_address', 'label', 'created_by', 'host_scope']; // host_scope: spec 368e amendment 1 (NULL = the server's company)

    public function creator()
    {
        return $this->belongsTo(\App\Models\User::class, 'created_by');
    }

    /**
     * Spec 368e amendment 1: the host_key values (the virtual COALESCE(host_scope, ''), migration 368630) of $co's rows.
     * The server's company: '' (NULL, every old row) and its own slug; another company: its slug.
     *
     * @return list<string>
     */
    public static function hostKeys(string $co): array
    {
        return \App\Support\Company::isDefault($co) ? ['', $co] : [$co];
    }

    /**
     * The login gate's read: is $ip on the signed-in user's company's list. One read by UNIQUE(ip_address, host_key). One company:
     * today's query (ip_address only).
     */
    public static function allows(string $ip): bool
    {
        $q = static::where('ip_address', $ip);
        if (!\App\Support\Company::single()) $q->whereIn('host_key', self::hostKeys(\App\Support\Company::current()));

        return $q->exists();
    }
}
