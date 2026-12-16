<?php

namespace App\Models;

use App\Services\CompanyIsolation\SharedRows;
use App\Support\Company;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Isang sequence ng chatbot (drip): mga step na may delay, bawat isa ay nagpapatakbo ng published na flow. */
class ChatbotSequence extends Model
{
    public const MAX_STEPS = 50;

    /**
     * Ang send_from, send_to at outside_window ay nasa table pa pero hindi na ginagamit: ang step ay sa delay nito, anumang
     * oras, at tinatapos ang subscription (outside 24h) kapag lampas 24 oras mula sa huling mensahe ng customer.
     */
    protected $fillable = ['name', 'description', 'active', 'exit_on_reply'];

    protected $casts = ['active' => 'boolean', 'exit_on_reply' => 'boolean'];

    /** Anumang sulat o bura: ang naka-cache na ayos ng bot (BotConfigCache) ay binubura. */
    protected static function booted(): void
    {
        // Spec 415: a new sequence is its creator's company's (host_scope, NULL = the server's own; one company: NULL).
        static::creating(function (self $m) {
            if ($m->getAttribute('host_scope') === null && ($v = Company::hostValue()) !== null && \App\Support\HostColumn::has($m->getTable())) $m->setAttribute('host_scope', $v);
        });
        static::saved(fn (self $m) => \App\Services\Chatbot\BotConfigCache::forgetSequence((int) $m->id));
        static::deleted(fn (self $m) => \App\Services\Chatbot\BotConfigCache::forgetSequence((int) $m->id));
    }

    /**
     * Spec 415: the sequences $co (default: the current company) sees: its own (host_scope) and the ones it shares with
     * their owner (SharedRows::SEQUENCES_SHARED: used by its pages before 415). Their subscribers are always read on the
     * company's own pages only. With one company on the server the query is unchanged. A page reads through this scope;
     * sending reads a sequence by id without it, so a shared sequence keeps sending for every company that uses it.
     */
    public function scopeOfCompany(Builder $q, ?string $co = null): Builder
    {
        if (($co === null && Company::single()) || !\App\Support\HostColumn::has($q->getModel()->getTable())) return $q; // before the 415 migration: as before
        $co ??= Company::current();
        $shared = SharedRows::sharedSequences()[$co] ?? [];
        $host = $q->getModel()->qualifyColumn('host_scope');
        $id = $q->getModel()->qualifyColumn('id');

        return $q->where(function ($w) use ($co, $shared, $host, $id) {
            $w->where(fn ($own) => Company::scopeHost($own, $host, $co));
            if ($shared !== []) $w->orWhereIn($id, $shared);
        });
    }

    /** Spec 415: whether $id is a sequence the current company sees (one company: whether it exists). */
    public static function visible(int $id): bool
    {
        return self::query()->ofCompany()->whereKey($id)->exists();
    }

    /** Spec 415: whether another sequence the current company sees has $name (names are unique per company). */
    public static function nameTaken(string $name, ?int $ignore = null): bool
    {
        return self::query()->ofCompany()->where('name', $name)->when($ignore, fn ($q) => $q->whereKeyNot($ignore))->exists();
    }

    public function steps(): HasMany
    {
        return $this->hasMany(ChatbotSequenceStep::class, 'sequence_id')->orderBy('position');
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(ChatbotSequenceSubscription::class, 'sequence_id');
    }
}
