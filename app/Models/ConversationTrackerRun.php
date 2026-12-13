<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ConversationTrackerRun extends Model
{
    use \App\Models\Concerns\BelongsToCompany; // spec 368d slice D: one company's rows; host_scope NULL = the server's company

    protected $fillable = [
        'status',
        'total_settings',
        'total_processed',
        'total_inserted',
        'total_updated',
        'total_skipped',
        'total_failed',
        'message',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'started_at'  => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function sheets(): HasMany
    {
        return $this->hasMany(ConversationTrackerRunSheet::class, 'run_id');
    }
}
