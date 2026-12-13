<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GsheetGroup extends Model
{
    use \App\Models\Concerns\BelongsToCompany; // spec 368d slice D: one company's rows; host_scope NULL = the server's company

    protected $fillable = [
        'name',
        'likha_url',
        'macro_url',
        'after_url',
        'sort_order',
    ];
}
