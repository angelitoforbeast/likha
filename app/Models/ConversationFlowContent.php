<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConversationFlowContent extends Model
{
    use \App\Models\Concerns\BelongsToCompanyPage; // spec 368d slice D: the rows of the current company's pages (page_name)

    protected $fillable = [
        'page_name',
        'flow_name',
        'bubbles',
    ];

    protected $casts = [
        'bubbles' => 'array',
    ];
}
