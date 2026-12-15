<?php

namespace App\Services\SiteReads\Pages\Checker1;

use App\Models\User;
use App\Services\Checker1\Checker1Edits;
use App\Services\SiteReads\Pages\PageWrite;

/**
 * Spec 394 action `checker1-validate`: the page's Validate button (MacroOutputController::validateAddresses) for up to
 * MAX rows of the person's company and team (any other id refuses the whole call; the web page leaves them out). Then
 * Checker1Edits::validate, the web page's own check: the answer per row, validate_2 and the staff events.
 */
final class Checker1Validate implements PageWrite
{
    public const MAX = 500;

    public function action(): string
    {
        return 'checker1-validate';
    }

    public function navPath(): string
    {
        return Checker1Access::NAV;
    }

    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'list', 'min:1', 'max:' . self::MAX],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ];
    }

    public function write(array $input, User $siteUser): array
    {
        $ids = array_values(array_map('intval', $input['ids']));
        Checker1Rows::mine($ids, $siteUser);

        $results = Checker1Edits::validate($ids);

        // Validate writes validate_2, which moves the rows' updated_at: the screen's next edit needs the new values.
        return ['results' => $results, 'updated_at' => Checker1Rows::tokens($ids)];
    }
}
