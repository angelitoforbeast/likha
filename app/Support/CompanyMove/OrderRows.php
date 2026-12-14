<?php

namespace App\Support\CompanyMove;

use App\Support\Company;

/**
 * Spec 372 after 368c-5: every moved order needs its macro_output_pages row with the moved company. On the target an
 * order with no row is the target's own company's (OrderPages, NULL = the server's), and `company:tag-own` would write
 * that row for it. So each macro_output batch writes its rows in the same transaction (Copier::orderRows):
 *
 * - macro_output_id: the moved order id (source id + offset);
 * - page_id: the source's own row when it has one (orders saved since 368c-5 on the source), else the source's botcake
 *   page id of the order's page name (active rows first, else the newest inactive one, as tag-own does), else NULL;
 * - host_scope: the moved company (never NULL: NULL is the target's company);
 * - created_at: the source row's, else NULL (as tag-own: the "Pages without a page ID" screen reads recent rows only).
 */
class OrderRows
{
    public const TABLE = 'macro_output_pages';

    /** @var array<string, string>|null page key => botcake page id of the source */
    private ?array $pageIds = null;

    private ?bool $sourceHasTable = null;

    public function __construct(private Context $ctx)
    {
    }

    /**
     * @param array<int, array<string, mixed>> $orders moved macro_output rows (ids already + offset)
     * @return array<int, array<string, mixed>> the rows to write: orders on the target that have no row yet
     */
    public function for(array $orders): array
    {
        $o = $this->ctx->offset;
        $ids = array_map(fn ($r) => (int) $r['id'], $orders);
        $tgt = $this->ctx->target();
        $there = $have = [];
        $source = [];
        // 372p: IN lists of at most CHUNK ids (a batch is up to 5,000 orders; MySQL drops its range optimizer on long lists)
        foreach (array_chunk($ids, Copier::IN_CHUNK) as $chunk) {
            foreach ($tgt->table('macro_output')->whereIn('id', $chunk)->pluck('id') as $v) $there[(int) $v] = true;
            foreach ($tgt->table(self::TABLE)->whereIn('macro_output_id', $chunk)->pluck('macro_output_id') as $v) $have[(int) $v] = true;
            if (!$this->sourceHasTable()) continue;
            foreach ($this->ctx->source()->table(self::TABLE)->whereIn('macro_output_id', array_map(fn ($id) => $id - $o, $chunk))->get() as $s) {
                $source[(int) $s->macro_output_id + $o] = $s;
            }
        }
        $out = [];
        foreach ($orders as $r) {
            $id = (int) $r['id'];
            if (!isset($there[$id]) || isset($have[$id])) continue;
            $s = $source[$id] ?? null;
            $pageId = $s !== null ? ($s->page_id ?? null) : ($this->pageIds()[Company::pageKey((string) ($r['PAGE'] ?? ''))] ?? null);
            $out[] = ['macro_output_id' => $id, 'page_id' => $pageId, 'host_scope' => $this->ctx->co, 'created_at' => $s->created_at ?? null];
        }

        return $out;
    }

    private function sourceHasTable(): bool
    {
        return $this->sourceHasTable ??= $this->ctx->source()->getSchemaBuilder()->hasTable(self::TABLE);
    }

    /** @return array<string, string> */
    private function pageIds(): array
    {
        if ($this->pageIds !== null) return $this->pageIds;
        $active = $inactive = [];
        $this->ctx->source()->table('page_settings')->where('provider', 'botcake')->where('key', 'page_id')->orderBy('id')
            ->get(['page_name', 'value', 'active'])->each(function ($s) use (&$active, &$inactive) {
                $id = trim((string) $this->ctx->plain($s->value, true));
                if (!preg_match('/^\d{1,30}$/', $id)) return;
                $k = Company::pageKey($s->page_name);
                if ($s->active) $active[$k] ??= $id;
                else $inactive[$k] = $id;
            });

        return $this->pageIds = $active + $inactive;
    }
}
