<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdAccount extends Model
{
    use \App\Models\Concerns\BelongsToCompany; // spec 368: host_scope = the company (NULL = the default company)
    protected $table = 'ad_accounts';

    protected $fillable = [
        'ad_account_id',
        'name',
        'created_by',
        'active',
        'replaced_at',
        'replaced_by',
        'action',
    ];

    protected $casts = [
        'active'      => 'boolean',
        'created_by'  => 'integer',
        'replaced_by' => 'integer',
        'replaced_at' => 'datetime',
    ];
}
