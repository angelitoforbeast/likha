<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConversationFlowContent extends Model
{
    use \App\Models\Concerns\HasPageRows; // spec 368m: the current company's rows (host_scope; before it, by page name as 368d)

    protected $fillable = [
        'page_name',
        'flow_name',
        'bubbles',
    ];

    protected $casts = [
        'bubbles' => 'array',
    ];
}
