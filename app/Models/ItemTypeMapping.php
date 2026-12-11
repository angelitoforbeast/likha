<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ItemTypeMapping extends Model
{
    use \App\Models\Concerns\BelongsToCompany; // spec 368: host_scope = the company (NULL = the default company)
    protected $fillable = ['item_type', 'item_name'];
}
