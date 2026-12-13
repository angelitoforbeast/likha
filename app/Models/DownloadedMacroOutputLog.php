<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DownloadedMacroOutputLog extends Model
{
    use \App\Models\Concerns\BelongsToCompany; // spec 368c (#28): the downloading user's company; host_scope NULL = the server's company

    public $timestamps = false;

    protected $fillable = [
        'timestamp',
        'page',
        'downloaded_by',
        'downloaded_at',
    ];
}
