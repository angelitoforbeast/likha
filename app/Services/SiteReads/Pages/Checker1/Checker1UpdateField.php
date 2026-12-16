<?php

namespace App\Services\SiteReads\Pages\Checker1;

use App\Models\MacroOutput;
use App\Models\User;
use App\Services\Checker1\Checker1Edits;
use App\Services\OrderEncode\OrderPages;
use App\Services\SiteReads\Pages\PageRefused;
use App\Services\SiteReads\Pages\PageWrite;

/**
 * Spec 394 action `checker1-update-field`: one cell of the Checker 1 grid, as the page's blur/change save
 * (MacroOutputController::updateField): the web rules (id, field, value nullable string) and only the grid's columns
 * the person's role sees (ITEM_NAME and COD for the roles the page shows them to), STATUS one of the page's choices.
 * The row must be theirs and unchanged since their read (updated_at); then Checker1Edits::updateField, the web page's
 * own edit: value, log line, flags, staff event and recount, as that person.
 */
final class Checker1UpdateField implements PageWrite
{
    public const VALUE_MAX = 5000;

    public function action(): string
    {
        return 'checker1-update-field';
    }

    public function navPath(): string
    {
        return Checker1Access::NAV;
    }

    public function rules(): array
    {
        return [
            'id' => ['required', 'integer', 'min:1'],
            'field' => ['required', 'string', 'in:' . implode(',', Checker1Access::FIELDS)],
            'value' => ['present', 'nullable', 'string', 'max:' . self::VALUE_MAX],
            'updated_at' => ['present', 'nullable', 'string', 'max:32'],
        ];
    }

    public function write(array $input, User $siteUser): array
    {
        $id = (int) $input['id'];
        $field = (string) $input['field'];
        $value = (string) ($input['value'] ?? '');
        if (!in_array($field, Checker1Access::fields($siteUser), true)) throw new PageRefused('actor');
        if ($field === 'STATUS' && !in_array($value, Checker1Access::STATUSES, true)) {
            throw new PageRefused('invalid', 'Check the values and try again.', ['errors' => ['value' => 'Choose PROCEED, CANNOT PROCEED, ODZ or blank.']]);
        }

        return Checker1Rows::locked([$id], function () use ($id, $field, $value, $input, $siteUser) {
            $rows = Checker1Rows::mine([$id], $siteUser);
            Checker1Rows::unchanged($rows, [$id => (string) ($input['updated_at'] ?? '')]);

            // The web controller's own steps from here.
            $record = MacroOutput::findOrFail($id);
            OrderPages::ensure((int) $record->id, $record->PAGE);
            $changed = Checker1Edits::updateField($record, $field, $value);

            return ['id' => $id, 'changed' => $changed, 'updated_at' => Checker1Rows::tokens([$id])[(string) $id] ?? null];
        });
    }
}
