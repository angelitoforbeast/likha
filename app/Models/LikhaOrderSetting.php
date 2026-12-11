<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LikhaOrderSetting extends Model
{
    use \App\Models\Concerns\BelongsToCompany; // spec 368: host_scope = the company (NULL = the default company)
    protected $fillable = ['sheet_url', 'spreadsheet_title', 'sheet_id', 'range', 'is_archived'];

    protected $casts = [
        'is_archived' => 'boolean',
    ];

}
