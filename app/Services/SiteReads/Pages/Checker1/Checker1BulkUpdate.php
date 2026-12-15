<?php

namespace App\Services\SiteReads\Pages\Checker1;

use App\Models\User;
use App\Services\Checker1\Checker1Edits;
use App\Services\SiteReads\Pages\PageRefused;
use App\Services\SiteReads\Pages\PageWrite;
use Illuminate\Support\Facades\DB;

/**
 * Spec 394 action `checker1-bulk-update`: the bulk save (MacroOutputController::bulkUpdate) for up to MAX rows: each
 * {id, updated_at, fields}, fields only the grid's columns the person's role sees, STATUS one of the page's choices, an
 * empty value written as NULL (as the web form's empty field). Every row must be theirs and unchanged since their read,
 * else nothing is written. Then Checker1Edits::bulkUpdate, the web page's own save (values, staff events, recount, no
 * log line, as the web save); its update moves updated_at, so the next write's check sees the change.
 */
final class Checker1BulkUpdate implements PageWrite
{
    public const MAX = 100;

    public function action(): string
    {
        return 'checker1-bulk-update';
    }

    public function navPath(): string
    {
        return Checker1Access::NAV;
    }

    public function rules(): array
    {
        return [
            'records' => ['required', 'array', 'min:1', 'max:' . self::MAX],
            'records.*' => ['required', 'array:id,updated_at,fields'],
            'records.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'records.*.updated_at' => ['present', 'nullable', 'string', 'max:32'],
            'records.*.fields' => ['required', 'array', 'min:1', 'array:' . implode(',', Checker1Access::FIELDS)],
            'records.*.fields.*' => ['present', 'nullable', 'string', 'max:' . Checker1UpdateField::VALUE_MAX],
        ];
    }

    public function write(array $input, User $siteUser): array
    {
        $allowed = Checker1Access::fields($siteUser);
        $map = [];
        $sent = [];
        foreach ($input['records'] as $r) {
            $fields = [];
            foreach ($r['fields'] as $field => $value) {
                if (!in_array($field, $allowed, true)) throw new PageRefused('actor');
                $value = $value === null || $value === '' ? null : (string) $value;
                if ($field === 'STATUS' && !in_array((string) $value, Checker1Access::STATUSES, true)) {
                    throw new PageRefused('invalid', 'Check the values and try again.', ['errors' => ['records' => 'Choose PROCEED, CANNOT PROCEED, ODZ or blank.']]);
                }
                $fields[$field] = $value;
            }
            $map[(int) $r['id']] = $fields;
            $sent[(int) $r['id']] = (string) ($r['updated_at'] ?? '');
        }
        $ids = array_keys($map);

        return Checker1Rows::locked($ids, function () use ($ids, $map, $sent, $siteUser) {
            Checker1Rows::unchanged(Checker1Rows::mine($ids, $siteUser), $sent);
            // One transaction: a failure part way writes none of the rows (the web save has none; its rows are its own form's).
            DB::transaction(fn () => Checker1Edits::bulkUpdate($map));

            return ['ids' => $ids, 'updated_at' => Checker1Rows::tokens($ids)];
        });
    }
}
