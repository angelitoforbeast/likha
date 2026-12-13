<?php

namespace App\Services;

use App\Models\BotcakeMessage;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The rows of /chatblast/history (spec 362): what was processed between $from and $to, by the date it was processed.
 * A sent row by sent_at, any other History row by its last change (updated_at).
 *
 * Each date column gets its own query: status = 'sent' on sent_at, and the other statuses asked for (an explicit list,
 * never "<> 'sent'") on updated_at. One query with an OR over both columns left MySQL no index, so with Page = All it
 * read the whole table (spec 362). Each query here is a range on the index (status, sent_at, id, kind, page_name) or
 * (status, updated_at, id, kind, page_name): the counts read the index alone, and for one status the rows come in
 * (date, id) order. With a page picked, MySQL may use (page_name, status, …) instead. The sets never overlap (each
 * has its own statuses), so their counts add up and their rows merge without duplicates: the results are the old
 * query's, row for row.
 */
final class ChatblastHistory
{
    /** The spec 362 index of each date column (migration 2026_12_08_362000). */
    public const INDEXES = [
        'sent_at' => 'botcake_messages_history_sent_index',
        'updated_at' => 'botcake_messages_history_updated_index',
    ];

    /** The INDEXES that exist on this database (MySQL only), looked up once. */
    private ?array $present = null;

    public function __construct(
        public readonly Carbon $from,
        public readonly Carbon $to,
        private readonly string $page = '',
        private readonly string $kind = '',
        private readonly string $search = '',
    ) {}

    /** One query per date column for these statuses, keyed by the column (none for a column with no status asked for). */
    public function queries(array $statuses): array
    {
        $queries = [];
        if (in_array('sent', $statuses, true)) {
            $queries['sent_at'] = $this->narrowed(BotcakeMessage::where('status', 'sent')->whereBetween('sent_at', [$this->from, $this->to]));
        }
        $other = array_values(array_unique(array_diff($statuses, ['sent'])));
        if ($other !== []) {
            $queries['updated_at'] = $this->narrowed(BotcakeMessage::whereIn('status', $other)->whereBetween('updated_at', [$this->from, $this->to]));
        }

        return $queries;
    }

    /** The count per status, sequence and page: one grouped query per date column, put together. */
    public function grouped(array $statuses): Collection
    {
        return collect($this->countQueries($statuses))->flatMap(fn (Builder $q) => $q->get());
    }

    /**
     * The grouped count queries grouped() runs. With Page = All on MySQL they name their index (FORCE INDEX), when it
     * exists: for a month or more of rows MySQL's estimate sent the sent count to (status, created_at) with a row
     * lookup per counted row (~1 s warm for 31 days) instead of the index that holds every column it reads (spec 362
     * result). With a page picked, (page_name, status, date) is the narrower range, so MySQL chooses.
     */
    public function countQueries(array $statuses): array
    {
        $out = [];
        foreach ($this->queries($statuses) as $column => $q) {
            $out[$column] = $this->hinted($q, $column)->selectRaw('status, kind, page_name, COUNT(*) AS n')->groupBy('status', 'kind', 'page_name');
        }

        return $out;
    }

    private function hinted(Builder $q, string $column): Builder
    {
        if ($this->page !== '' || !in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) return $q;
        $this->present ??= collect(DB::select(
            'SELECT DISTINCT INDEX_NAME AS i FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME IN (?, ?)',
            ['botcake_messages', ...array_values(self::INDEXES)]
        ))->pluck('i')->all();

        return in_array(self::INDEXES[$column], $this->present, true) ? $q->forceIndex(self::INDEXES[$column]) : $q;
    }

    /**
     * One page of rows, newest first by $orderBy (sent_at or updated_at), id as the tie-break; NULL dates last.
     *
     * One part per status (sent on sent_at, any other on updated_at): for one status the index gives the rows already
     * in (date, id) order, so a part reads only its first $offset + $limit entries and fetches those rows, where two
     * statuses in one query (Failed: failed and field_mismatch) made MySQL fetch and sort every row of the range. With
     * several parts, each gives its first $offset + $limit rows in that order and the union is ordered and cut once
     * more, which is the same page as ordering the whole set.
     */
    public function rows(array $statuses, string $orderBy, int $offset, int $limit, array $columns): Collection
    {
        return $this->rowsQuery($statuses, $orderBy, $offset, $limit, $columns)?->get() ?? collect();
    }

    /** The query rows() runs (null when no status is asked for). */
    public function rowsQuery(array $statuses, string $orderBy, int $offset, int $limit, array $columns): ?Builder
    {
        $queries = array_merge(...array_map(fn (string $s) => array_values($this->queries([$s])), array_values(array_unique($statuses))));
        if ($queries === []) return null;
        if (count($queries) === 1) return $this->ordered($queries[0]->select($columns), $orderBy)->offset($offset)->limit($limit);

        // The parts also give the date and id the order needs; the outer query reads only $columns from their union.
        $partColumns = array_values(array_unique(array_merge($columns, [$orderBy === 'sent_at' ? 'sent_at' : 'updated_at', 'id'])));
        $parts = array_map(fn (Builder $q) => $this->ordered($q->select($partColumns), $orderBy)->limit($offset + $limit), $queries);
        $union = array_shift($parts);
        foreach ($parts as $part) $union->unionAll($part);

        return $this->ordered(BotcakeMessage::query()->fromSub($union, 'botcake_messages')->select($columns), $orderBy)->offset($offset)->limit($limit);
    }

    /** Page, sequence and search, as the History filter always had them; spec 368b: the current company's pages only. */
    private function narrowed(Builder $q): Builder
    {
        Company::scope($q, 'page_name');
        if ($this->page !== '') $q->where('page_name', $this->page);
        if ($this->kind !== '') $q->where('kind', $this->kind);
        if ($this->search !== '') {
            $s = $this->search;
            $q->where(fn ($w) => $w->where('waybill', $s)->orWhere('fb_name', 'like', addcslashes($s, '%_\\') . '%'));
        }

        return $q;
    }

    /** Newest first. MySQL and SQLite put NULL last in DESC; on PostgreSQL sent_at gets NULLS LAST, as it always did. */
    private function ordered(Builder $q, string $orderBy): Builder
    {
        $col = $orderBy === 'sent_at' ? 'sent_at' : 'updated_at';
        $col === 'sent_at' && DB::getDriverName() === 'pgsql' ? $q->orderByRaw('sent_at DESC NULLS LAST') : $q->orderByDesc($col);

        return $q->orderByDesc('id');
    }
}
