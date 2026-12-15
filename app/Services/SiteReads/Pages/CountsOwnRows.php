<?php

namespace App\Services\SiteReads\Pages;

/**
 * Spec 398 (integration): a spec 396 page read inside the spec 393 controller. Those reads build {data, rows, capped?}
 * (their own row count, often of nested lists); the 393 controller answers the data itself, so the count travels as
 * data._rows (and a cut list as data._capped), which the controller takes out into meta. A class using this sets
 * ROWS = null, so the controller never cuts a list of it: a 396 read refuses too_large instead of answering part.
 */
trait CountsOwnRows
{
    /** @param array{data: array<string, mixed>, rows: int, capped?: bool} $out */
    private static function unwrap(array $out): array
    {
        $data = $out['data'];
        $data['_rows'] = (int) $out['rows'];
        if (($out['capped'] ?? false) === true) $data['_capped'] = true;

        return $data;
    }
}
