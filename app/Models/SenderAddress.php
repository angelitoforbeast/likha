<?php

namespace App\Models;

use App\Support\Company;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SenderAddress extends Model
{
    use \App\Models\Concerns\BelongsToCompany; // spec 368c (#10): host_scope = the company (NULL = the default company)

    protected $table = 'sender_addresses';

    protected $fillable = [
        'jnt_sender_phone',
        'jnt_sender_prov',
        'jnt_sender_city',
        'jnt_sender_area',
        'jnt_sender_address',
    ];

    /**
     * Spec 368c (#10): the latest sender address row of $co (the company of the order's page; default: the current
     * company), or null. With one company on the server it is today's query (the latest row, no company clause).
     */
    public static function latestFor(?string $co = null): ?object
    {
        if (!Schema::hasTable('sender_addresses')) return null;
        $q = DB::table('sender_addresses');
        if (!Company::single()) Company::scopeHost($q, 'host_scope', $co ?? Company::current());

        return $q->orderByDesc('id')->first();
    }

    /** latestFor() the company of an order's page (an empty page: the current company). One company: today's query. */
    public static function latestForPage(?string $page): ?object
    {
        if (Company::single()) return self::latestFor();
        $page = trim((string) $page);

        return self::latestFor($page === '' ? null : (Company::ofPage($page) ?? Company::current()));
    }
}
