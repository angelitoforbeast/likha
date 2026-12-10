<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class QueueManagerLog extends Model
{
    /**
     * Spec 368 (owner's answer to Q4): the queue tables are shared, so clearing them clears both companies' jobs.
     * Allowed for now; every use is logged here with the user's company and the rows deleted per queue.
     */
    public const WARNING = 'This clears the whole queue for both companies.';

    protected $fillable = [
        'action',
        'user_id',
        'user_name',
        'user_email',
        'user_role',
        'ip',
        'details',
    ];

    protected $casts = [
        'details' => 'array',
    ];

    /** One audit row (user, the user's company, details). Never throws: the audit must not block the action. */
    public static function record(string $action, array $details = [], ?Request $request = null): void
    {
        try {
            $user = Auth::user();
            self::create([
                'action'     => $action,
                'user_id'    => $user?->id,
                'user_name'  => $user?->name,
                'user_email' => $user?->email,
                'user_role'  => trim((string) ($user?->employeeProfile?->role ?? '')) ?: null,
                'ip'         => $request?->ip(),
                'details'    => ['company' => \App\Support\Company::ofUser($user)] + $details,
            ]);
        } catch (\Throwable $e) {
            Log::warning('queue-manager: audit log write failed — ' . $e->getMessage());
        }
    }

    /** Rows per queue name of a queue table (jobs, failed_jobs), read before it is cleared. @return array<string, int> */
    public static function perQueue(string $table): array
    {
        return DB::table($table)->selectRaw('queue, COUNT(*) as n')->groupBy('queue')->orderBy('queue')->pluck('n', 'queue')
            ->map(fn ($n) => (int) $n)->all();
    }

    /**
     * Runs a whole-queue clear: on success $work returns the details to log (with 'deleted' per table and queue);
     * on failure one row with the error class only, then the error goes on.
     */
    public static function clear(string $action, array $tables, ?Request $request, callable $work): mixed
    {
        try {
            [$response, $details] = $work();
        } catch (\Throwable $e) {
            self::record($action, ['ok' => false, 'tables' => $tables, 'error' => get_class($e)], $request);
            throw $e;
        }
        self::record($action, ['ok' => true, 'tables' => $tables] + $details, $request);

        return $response;
    }
}
