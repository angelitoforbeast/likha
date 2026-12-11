<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PageJntMapping extends Model
{
    // Spec 368d amendment C1: a page's J&T account mapping is its company's (host_scope NULL = the server's own company),
    // so two companies can map the same channel name. One company: no clause, new rows keep NULL.
    use BelongsToCompany;

    protected $table = 'page_jnt_mappings';
    protected $guarded = [];

    public function account(): BelongsTo
    {
        return $this->belongsTo(JntAccount::class, 'jnt_account_id');
    }
}
