<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AllowedIp extends Model
{
    protected $fillable = ['ip_address', 'label', 'created_by', 'host_scope']; // host_scope: spec 368e amendment 1 (NULL = the server's company)

    public function creator()
    {
        return $this->belongsTo(\App\Models\User::class, 'created_by');
    }
}
