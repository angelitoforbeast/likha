<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UploadLog extends Model
{
    use \App\Models\Concerns\BelongsToCompany; // spec 368c (#7): host_scope = the company (NULL = the default company)

    protected $table = 'upload_logs';

    // kung dati naka-$guarded = [], puwede mo nang iwan;
    // pero para sure, gawin nating explicit:
    protected $fillable = [
        'type',
        'disk',
        'path',
        'original_name',
        'mime_type',
        'size',
        'status',
        'processed_rows',
        'total_rows',
        'inserted',
        'updated',
        'skipped',
        'error_rows',
        'error_message',
        'errors_path',
        'started_at',
        'finished_at',
        'batch_at',         // ✅ IMPORTANT
        'user_id',          // ✅ kung sino nag-upload (nullable for pre-tracking rows)
        'user_email',       // ✅ persists kahit user gets deleted
        'file_created_at',  // ✅ dcterms:created mula sa XLSX (kelan in-export)
        'file_modified_at', // ✅ dcterms:modified (kelan last-edited)
        'protected_details',// ✅ per-field protected counts (JSON)
    ];

    protected $casts = [
        'started_at'        => 'datetime',
        'finished_at'       => 'datetime',
        'batch_at'          => 'datetime',  // ✅ para Carbon na pag kinuha sa Job
        'file_created_at'   => 'datetime',
        'file_modified_at'  => 'datetime',
        'protected_details' => 'array',     // ✅ JSON ↔ PHP array
    ];
}
