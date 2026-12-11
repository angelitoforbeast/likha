<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConversationTracker extends Model
{
    use \App\Models\Concerns\BelongsToCompanyPage; // spec 368d slice D: the rows of the current company's pages (page_name)

    protected $fillable = [
        'subscription_date',
        'subscription_date_raw',
        'upload_date',
        'upload_date_raw',
        'page_name',
        'name',
        'phone_number',
        'contact_id',
        'all_cx_details',
        'response_tracker',
        'imported_run_id',
    ];

    protected $casts = [
        'subscription_date' => 'datetime',
        'upload_date'       => 'datetime',
    ];
}
