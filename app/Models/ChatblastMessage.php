<?php

namespace App\Models;

use App\Support\Company;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Isang mensahe ng chatblast (gaya ng flow sa Botcake): pangalan at mga bersyon ng text na ginagamit ng mga sequence. */
class ChatblastMessage extends Model
{
    protected $fillable = ['name', 'versions', 'log'];

    protected $casts = [
        'versions' => 'array',
        'log'      => 'array',
    ];

    /** Spec 415: a new message is its creator's company's (host_scope, NULL = the server's own; one company: NULL). */
    protected static function booted(): void
    {
        static::creating(function (self $m) {
            if ($m->getAttribute('host_scope') === null && ($v = Company::hostValue()) !== null && \App\Support\HostColumn::has($m->getTable())) $m->setAttribute('host_scope', $v);
        });
    }

    /**
     * Spec 415: the messages $co (default: the current company) sees: its own (host_scope) and the messages its own
     * sequences send (a message sent by sequences of two companies, from before 415, is listed for both and keeps
     * sending for both). With one company on the server the query is unchanged. Sending reads a message by id, without
     * this scope.
     */
    public function scopeOfCompany(Builder $q, ?string $co = null): Builder
    {
        if (($co === null && Company::single()) || !\App\Support\HostColumn::has($q->getModel()->getTable())) return $q; // before the 415 migration: as before
        $co ??= Company::current();
        $used = self::usedBy($co);
        $host = $q->getModel()->qualifyColumn('host_scope');
        $id = $q->getModel()->qualifyColumn('id');

        return $q->where(function ($w) use ($co, $used, $host, $id) {
            $w->where(fn ($own) => Company::scopeHost($own, $host, $co));
            if ($used !== []) $w->orWhereIn($id, $used);
        });
    }

    /** @return list<int> the ids of the messages the sequences of $co send (chatblast_campaigns.step_messages) */
    public static function usedBy(string $co): array
    {
        $ids = [];
        foreach (Company::scopeHost(ChatblastCampaign::withoutGlobalScope('company'), 'host_scope', $co)->pluck('step_messages') as $steps) {
            foreach ((array) $steps as $m) if (is_numeric($m) && (int) $m > 0) $ids[(int) $m] = true;
        }

        return array_keys($ids);
    }

    /** Spec 415: whether $id is a message the current company sees (one company: whether it exists). */
    public static function visible(int $id): bool
    {
        return self::query()->ofCompany()->whereKey($id)->exists();
    }

    /** Spec 415: whether another message the current company sees has $name (names are unique per company). */
    public static function nameTaken(string $name, ?int $ignore = null): bool
    {
        return self::query()->ofCompany()->where('name', $name)->when($ignore, fn ($q) => $q->whereKeyNot($ignore))->exists();
    }
}
