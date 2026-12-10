<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Isang campaign ng /chatblast: trigger na J&T status, mga page, window, mga araw ng text, mode at on/off. */
class ChatblastCampaign extends Model
{
    use \App\Models\Concerns\BelongsToCompany; // spec 368: host_scope = the company (NULL = the default company)
    /** Lahat maliban sa log (na maaaring malaki): para sa pagbuo, pagpapadala at listahan. */
    public const COLUMNS = [
        'id', 'kind', 'name', 'statuses', 'pages', 'window_days', 'days', 'requires_on_delivery', 'mode', 'send_times', 'active',
        'auto_ran_at', 'mode_changed_by', 'mode_changed_at', 'weekdays', 'step_times', 'daily_cap', 'step_messages', 'send_range', 'auto_runs', 'created_at', 'updated_at',
    ];

    protected $fillable = [
        'kind', 'name', 'statuses', 'pages', 'window_days', 'days', 'requires_on_delivery', 'mode', 'send_times', 'active',
        'auto_ran_at', 'mode_changed_by', 'mode_changed_at', 'log', 'weekdays', 'step_times', 'daily_cap', 'step_messages', 'send_range', 'auto_runs',
    ];

    protected $casts = [
        'statuses'             => 'array',
        'pages'                => 'array',
        'window_days'          => 'integer',
        'days'                 => 'array',
        'requires_on_delivery' => 'boolean',
        'send_times'           => 'array',
        'active'               => 'boolean',
        'auto_ran_at'          => 'datetime',
        'mode_changed_at'      => 'datetime',
        'log'                  => 'array',
        'weekdays'             => 'array',
        'step_times'           => 'array',
        'daily_cap'            => 'integer',
        'step_messages'        => 'array',
        'send_range'           => 'array',
        'auto_runs'            => 'array',
    ];

    /** A broadcast (spec 263, ChatblastBroadcast) is a row of the same table: it is never a sequence to any query here. */
    protected static function booted(): void
    {
        static::addGlobalScope('sequences', fn (\Illuminate\Database\Eloquent\Builder $q) => $q->where($q->qualifyColumn('mode'), '<>', ChatblastBroadcast::MODE));
    }
}
