<?php

namespace Tests\Feature\OrderEncode;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * Spec 335, S-335.3: the checks of an order_encodes read that gets the ids first. The tests make and drop the two indexes
 * themselves, so they need no migration of them.
 */
trait ChecksIdsFirst
{
    private const LOOKUPS = ['order_encodes_macro_output_id' => 'macro_output_id', 'order_encodes_psid' => 'psid'];

    private function withoutIndexes(): void
    {
        foreach (self::LOOKUPS as $name => $column) DB::statement("DROP INDEX IF EXISTS $name");
    }

    private function withIndexes(): void
    {
        $this->withoutIndexes();
        foreach (self::LOOKUPS as $name => $column) DB::statement("CREATE INDEX $name ON order_encodes ($column)");
    }

    /** Runs $check without the two indexes, then with both. */
    private function withoutAndWithIndexes(callable $check): void
    {
        $this->withoutIndexes();
        $check('without the indexes');
        $this->withIndexes();
        $check('with both indexes');
    }

    /** @return array{0: mixed, 1: array<int, string>} the result of $read and the order_encodes selects it ran, in order */
    private function selects(callable $read): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = $read();
        DB::disableQueryLog();

        return [$result, array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => str_starts_with($q, 'select') && preg_match('/\bfrom "order_encodes"/', $q)))];
    }

    /**
     * The select that sorts gives only ids; each select that loads rows asks for ids and sorts nothing.
     * @param array<int, string> $selects
     */
    private function assertIdsFirst(array $selects, int $sorts, int $loads, string $what): void
    {
        $sorted = array_filter($selects, fn ($q) => str_contains($q, 'order by'));
        $loaded = array_filter($selects, fn ($q) => !str_contains($q, 'order by'));
        $this->assertCount($sorts, $sorted, "$what: the selects that sort\n" . implode("\n", $selects));
        $this->assertCount($loads, $loaded, "$what: the selects that load rows\n" . implode("\n", $selects));
        foreach ($sorted as $q) $this->assertStringStartsWith('select "id" from "order_encodes" where ', $q, "$what: what sorts gives only ids");
        foreach ($loaded as $q) $this->assertMatchesRegularExpression('/ where ("order_encodes"\.|"e"\.)?"id" (= \?|in \()/', $q, "$what: rows are loaded by id");
    }

    /** Deletes the row right after the next select that gives only ids: between the two steps. */
    private function deleteAfterIds(int $id): void
    {
        $done = false;
        DB::listen(function (QueryExecuted $q) use ($id, &$done) {
            if ($done || !str_starts_with($q->sql, 'select "id" from "order_encodes"')) return;
            $done = true;
            DB::table('order_encodes')->where('id', $id)->delete();
        });
    }
}
