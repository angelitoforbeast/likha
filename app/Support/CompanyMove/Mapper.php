<?php

namespace App\Support\CompanyMove;

use App\Support\Company;

/**
 * Spec 372: one source row → the row written to the target (or null: not copied).
 * Order: company filter, primary key + offset, id columns, ids inside values, whole-row rewrites, names that clash,
 * encrypted values (decrypted with the source key, encrypted with this server's key).
 */
class Mapper
{
    public function __construct(private Context $ctx)
    {
    }

    public function map(string $table, array $src): ?array
    {
        [$strategy, , $ids, $o] = Catalog::get($table);
        $ctx = $this->ctx;
        $row = $src;

        // every table with host_scope on the target (368c-368e host tables, and 368l/368m's page-level tables, which the
        // Catalog copies): a moved row says the moved company, never NULL (NULL is the target's own company)
        if ($strategy === 'host' || $ctx->hasColumn($table, 'host_scope')) {
            $scope = $src['host_scope'] ?? null;
            // a row of another company in the source database is not ours to move (its own database has it)
            if ($scope !== null && $scope !== '' && $scope !== $ctx->co) return null;
            $row['host_scope'] = $ctx->co;
        }
        if (isset($o['keep_moved'])) {
            $col = $o['keep_moved'];
            if (!Maps::copied($ids[$col], $ctx, (int) $src[$col])) return null;
        }
        if (Catalog::mapped($table) && !Maps::copied($table, $ctx, (int) $src['id'])) return null;

        $pk = Catalog::pk($table);
        if ($pk !== null && isset($src[$pk])) $row[$pk] = (int) $src[$pk] + $ctx->offset;
        foreach ($ids as $col => $ref) {
            if (array_key_exists($col, $src)) $row[$col] = $ctx->id($ref, $src[$col]);
        }
        foreach ($o['json'] ?? [] as $col => $fn) {
            if (array_key_exists($col, $src)) $row[$col] = JsonRemaps::$fn($src[$col], $ctx);
        }
        foreach ($o['rows'] ?? [] as $fn) $row = Rows::$fn($row, $src, $ctx);
        if (isset($o['differ']) && str_starts_with($o['differ'], 'suffix:')) {
            $col = substr($o['differ'], 7);
            $row[$col] = $this->free($table, $col, (string) $src[$col], (int) $row['id'], $col === 'handle' ? '-' : ' ');
        }
        if ($table === 'chatbot_flows' && ($src['template_code'] ?? null) !== null) {
            $row['template_code'] = $this->free($table, 'template_code', (string) $src['template_code'], (int) $row['id'], '-');
        }
        foreach ($o['enc'] ?? [] as $col) {
            if (array_key_exists($col, $row)) $row[$col] = $ctx->reencrypt($row[$col], "$table.$col");
        }
        foreach ($o['never'] ?? [] as $col) {
            if (array_key_exists($col, $row)) $row[$col] = null;
        }

        return $row;
    }

    /**
     * A value of a unique column that is free on the target: the source value, else "<value> (Likha)" (names) or
     * "<value>-likha" (handles, codes), then numbered. Free = no other target row has it and no other source row will
     * bring it. The moved row itself ($movedId) does not count, so a second run gives the same answer.
     */
    private function free(string $table, string $col, string $value, int $movedId, string $sep): string
    {
        $label = $sep === ' ' ? Company::name($this->ctx->co) : $this->ctx->co;
        $sourceId = $movedId - $this->ctx->offset;
        for ($n = 1; $n < 100; $n++) {
            $candidate = $n === 1 ? $value : ($sep === ' ' ? $value . ' (' . $label . ($n > 2 ? ' ' . ($n - 1) : '') . ')' : $value . '-' . strtolower($label) . ($n > 2 ? '-' . ($n - 1) : ''));
            $onTarget = $this->ctx->target()->table($table)->where($col, $candidate)->where('id', '<>', $movedId)->exists();
            $fromSource = $n > 1 && $this->ctx->source()->table($table)->where($col, $candidate)->where('id', '<>', $sourceId)->exists();
            if (!$onTarget && !$fromSource) return $candidate;
        }

        throw new \RuntimeException("No free $table.$col for " . $value);
    }
}
