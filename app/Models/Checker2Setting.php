<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Checker2Setting extends Model
{
    use \App\Models\Concerns\BelongsToCompany; // spec 368d slice D: one company's rows; host_scope NULL = the server's company

    protected $table = 'checker_2_settings';

    protected $fillable = [
        'sheet_name',
        'sheet_url',
        'sheet_range',
    ];
}
