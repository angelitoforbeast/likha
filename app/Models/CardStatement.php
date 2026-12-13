<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CardStatement extends Model
{
    use \App\Models\Concerns\BelongsToCompany; // spec 368c (#5): the company's statements only; host_scope NULL = the server's company

    protected $guarded = ['id'];

    protected $casts = [
        'period_start' => 'date',
        'period_end'   => 'date',
        'matched_at'   => 'datetime',
    ];

    public function lines()
    {
        return $this->hasMany(CardStatementLine::class)->orderBy('line_no');
    }
}
