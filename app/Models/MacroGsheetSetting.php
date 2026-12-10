<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MacroGsheetSetting extends Model
{
    use \App\Models\Concerns\BelongsToCompany; // spec 368: host_scope = the company (NULL = the default company)
    protected $fillable = [
        'gsheet_name',
        'sheet_url',
        'sheet_range',
        'is_archived',
    ];

    protected $casts = [
        'is_archived' => 'boolean',
    ];
}
