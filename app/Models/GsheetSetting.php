<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GsheetSetting extends Model
{
    use \App\Models\Concerns\BelongsToCompany; // spec 368: host_scope = the company (NULL = the default company)
    //
}
