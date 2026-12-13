<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BotcakePsidSetting extends Model
{
    use \App\Models\Concerns\BelongsToCompany; // spec 368d slice D: one company's rows; host_scope NULL = the server's company

    protected $table = 'botcake_psid_settings';

    protected $fillable = [
        'gsheet_name',
        'sheet_url',
        'sheet_range',
    ];
}
