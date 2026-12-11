<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CancelDetectorSetting extends Model
{
    use \App\Models\Concerns\BelongsToCompany; // spec 368d slice D: one company's rows; host_scope NULL = the server's company

    protected $fillable = [
        'sheet_url',
        'sheet_id',
        'spreadsheet_title',
        'selected_sheet_name',
        'range',
        'is_archived',
    ];

    protected $casts = [
        'is_archived' => 'boolean',
    ];
}
