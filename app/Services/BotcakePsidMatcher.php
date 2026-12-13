<?php

namespace App\Services;

use App\Models\BotcakePsid;
use App\Models\BotcakePsidSetting;
use App\Models\MacroOutput;
use App\Services\OrderEncode\OrderPages;
use App\Support\Company;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Ang Botcake PSID na naghihintay ng order: itinatala sa botcake_psids, sinusubukan ulit kada import run,
 * at kinokopya sa reorder ng parehong customer. Ang macro_output.botcake_psid pa rin ang sinusulatan, gaya dati.
 *
 * Conflict: kapag dalawa o higit pang magkaibang PSID ang iisang PAGE + fb_name, walang ikinakabit:
 * mas mabuti nang walang message kaysa maipadala ang waybill at COD sa maling tao. Ang placeholder na pangalan
 * ("Facebook User", PlaceholderName) ay hindi kailanman ginagamit sa pagkabit o pagkopya (spec 307).
 */
class BotcakePsidMatcher
{
    public const WAITING  = 'waiting';
    public const MATCHED  = 'matched';
    public const EXPIRED  = 'expired';
    public const CONFLICT = 'conflict';

    public const WAIT_DAYS = 30;
    public const REORDER_DAYS = 30;
    /** Spec 368h: order ids per UPDATE when the ids are selected first (more than one company). */
    public const WRITE_BATCH = 1000;

    /** Text sa column J ng sheet ayon sa status ng record. */
    public const SHEET_LABELS = [
        self::MATCHED  => 'imported',
        self::WAITING  => 'waiting',
        self::CONFLICT => 'conflict',
        self::EXPIRED  => 'expired',
    ];

    /** Mga J text na puwedeng burahin sa sheet (kapag kapareho ng record ang laman). */
    public const DELETABLE_LABELS = ['imported', 'waiting', 'conflict', 'expired'];

    public function norm(?string $s): string
    {
        return preg_replace('/\s+/', ' ', trim((string) ($s ?? '')));
    }

    protected function lower(string $s): string
    {
        return mb_strtolower($s, 'UTF-8');
    }

    protected function col(string $name): string
    {
        if (DB::getDriverName() === 'pgsql') {
            return '"' . str_replace('"', '""', $name) . '"';
        }
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /**
     * Ang order rows ng customer, gaya ng dating rule: eksaktong PAGE + fb_name muna, saka case-insensitive.
     * Null kapag wala pang order. Ang $since ay naglilimita sa case-insensitive na hanap (ts_date) para hindi
     * buong macro_output ang binabasa kada retry ng waiting.
     */
    public function orderQuery(string $page, string $name, ?string $since = null): ?Builder
    {
        // Ang "Facebook User" (placeholder) ay hindi pangalan ng iisang customer: walang order na makikilala rito (spec 307).
        if (PlaceholderName::is($name)) return null;

        // Spec 368h: the run's company's orders only, by order id (OrderPages; one company: no clause). A page name both
        // companies' orders use never gets one company's PSID sheet row written onto the other company's order.
        $exact = OrderPages::scope(MacroOutput::where('PAGE', $page)->where('fb_name', $name), 'PAGE');
        if ((clone $exact)->exists()) return $exact;

        $ci = OrderPages::scope(MacroOutput::whereRaw('LOWER(' . $this->col('PAGE') . ') = ?', [$this->lower($page)])
            ->whereRaw('LOWER(' . $this->col('fb_name') . ') = ?', [$this->lower($name)]), 'PAGE');
        if ($since !== null) {
            $ci->where('ts_date', '>=', $since);
        }

        return (clone $ci)->exists() ? $ci : null;
    }

    /** $pageId: ang page id ng naitalang record (kapag mayroon); kung wala, mula sa page settings ng pangalan. */
    protected function tableQuery(string $page, string $name, ?string $pageId = null): Builder
    {
        // Sheet records lang: ang Botcake API customers (source api) ay lookup, hindi kasaysayan ng sheet. Ang page ay
        // ayon sa page id muna (nakikita pa rin ang record bago palitan ang pangalan ng page), saka ang pangalan.
        return $this->tableBase($name)->ofPage($this->pageId($page, $pageId), $this->byPageName($page));
    }

    protected function tableBase(string $name): Builder
    {
        return BotcakePsid::where('source', 'sheet')->whereRaw('LOWER(fb_name) = ?', [$this->lower($name)]);
    }

    protected function byPageName(string $page): \Closure
    {
        return fn ($q) => $q->whereRaw('LOWER(page) = ?', [$this->lower($page)]);
    }

    /**
     * Ang page id ng record mismo kapag mayroon (ang lumang pangalan ng page na pinalitan na ay wala na sa active na
     * page settings), kung wala ay ang botcake.page_id ng pangalan.
     */
    protected function pageId(string $page, ?string $own = null): ?string
    {
        if (!BotcakePsid::hasPageId()) return null;
        $own = trim((string) $own);

        return $own !== '' ? $own : BotcakePsid::pageIdOf($page);
    }

    /** Ang naghihintay na sheet records ng customer → conflict (dalawang UPDATE, hindi OR: tingnan ang updateOfPage). */
    protected function conflictWaiting(string $page, string $name, ?string $pageId = null): void
    {
        BotcakePsid::updateOfPage(fn () => $this->tableBase($name)->where('status', self::WAITING), $this->pageId($page, $pageId),
            $this->byPageName($page), ['status' => self::CONFLICT, 'last_checked_at' => now()]);
    }

    protected function emptyPsid(Builder $q): Builder
    {
        return $q->where(function ($w) {
            $w->whereNull('botcake_psid')->orWhere('botcake_psid', '');
        });
    }

    /**
     * Isang sheet row (kumpleto ang page, pangalan at PSID): itala at subukang ikabit.
     * @return string ang status ng record
     */
    public function recordSheetRow(BotcakePsidSetting $setting, string $page, string $name, string $psid, string $sheetDate): string
    {
        $rec = $this->recordWaiting($setting, $page, $name, $psid, $sheetDate);

        if ($rec->status === self::WAITING) {
            $this->evaluate($rec, null);
        }

        return $rec->status;
    }

    /**
     * Lumang sheet row na "imported" na (naisulat na sa macro_output noon): itala bilang matched para mabura
     * rin sa sheet. Walang sinusulat sa macro_output; ang matched_rows ay ang bilang ng order row na may hawak
     * na ng PSID ngayon. Kapag may ibang PSID nang naitala para sa customer → conflict, gaya ng dati.
     * @return string|null ang status, o null kapag naitala na ang row
     */
    public function recordImported(BotcakePsidSetting $setting, string $page, string $name, string $psid, string $sheetDate): ?string
    {
        $exists = BotcakePsid::where('setting_id', $setting->id)
            ->where('page', $page)->where('fb_name', $name)->where('psid', $psid)
            ->where('sheet_date', $sheetDate)
            ->exists();
        if ($exists) return null;

        $otherPsid = $this->tableQuery($page, $name)->where('psid', '<>', $psid)->exists();
        $orders = $this->orderQuery($page, $name);
        $holding = $orders ? (clone $orders)->where('botcake_psid', $psid)->count() : 0;

        BotcakePsid::create([
            'setting_id'      => $setting->id,
            'page'            => $page,
            'fb_name'         => $name,
            'psid'            => $psid,
            'sheet_date'      => $sheetDate,
            'status'          => $otherPsid ? self::CONFLICT : self::MATCHED,
            'first_seen_at'   => now(),
            'matched_at'      => $otherPsid ? null : now(),
            'matched_rows'    => $otherPsid ? 0 : $holding,
            'last_checked_at' => now(),
        ] + BotcakePsid::pageIdAttr($this->pageId($page)));

        if ($otherPsid) {
            $this->conflictWaiting($page, $name);
            return self::CONFLICT;
        }

        return self::MATCHED;
    }

    /** Itala ang sheet row bilang waiting; ang parehong row na naitala na ay hindi dinodoble. */
    public function recordWaiting(BotcakePsidSetting $setting, string $page, string $name, string $psid, string $sheetDate): BotcakePsid
    {
        $rec = BotcakePsid::where('setting_id', $setting->id)
            ->where('page', $page)->where('fb_name', $name)->where('psid', $psid)
            ->where('sheet_date', $sheetDate)
            ->first();

        // Dobleng row sa sheet: iisang record lang.
        if (!$rec) {
            $rec = BotcakePsid::create([
                'setting_id'    => $setting->id,
                'page'          => $page,
                'fb_name'       => $name,
                'psid'          => $psid,
                'sheet_date'    => $sheetDate,
                'status'        => self::WAITING,
                'first_seen_at' => now(),
            ] + BotcakePsid::pageIdAttr($this->pageId($page)));
        }

        return $rec;
    }

    /**
     * Ikabit kung may order, o markahan conflict. Hindi nag-e-expire dito.
     * Isinusulat lang sa mga order row na walang laman ang botcake_psid.
     */
    protected function evaluate(BotcakePsid $rec, ?string $since): void
    {
        // Placeholder na pangalan: hindi kailanman ikakabit ayon sa pangalan (maraming customer ang "Facebook User"), kaya
        // conflict agad, gaya ng pangalang may dalawang PSID; hindi na ito sinusubukan ulit kada run (spec 307).
        if (PlaceholderName::is($rec->fb_name)) {
            $rec->update(['status' => self::CONFLICT, 'last_checked_at' => now()]);
            return;
        }

        $orders = $this->orderQuery($rec->page, $rec->fb_name, $since);

        $known = $this->tableQuery($rec->page, $rec->fb_name, $rec->page_id)->distinct()->pluck('psid')->all();
        if ($orders) {
            $onOrders = (clone $orders)->whereNotNull('botcake_psid')->where('botcake_psid', '<>', '')
                ->distinct()->pluck('botcake_psid')->all();
            $known = array_merge($known, $onOrders);
        }
        $known = array_values(array_unique(array_merge($known, [$rec->psid])));

        if (count($known) > 1) {
            $rec->update(['status' => self::CONFLICT, 'last_checked_at' => now()]);
            // Ang ibang naghihintay na PSID ng parehong customer ay hindi na rin ikakabit.
            $this->conflictWaiting($rec->page, $rec->fb_name, $rec->page_id);
            return;
        }

        if (!$orders) {
            $rec->update(['last_checked_at' => now()]);
            return;
        }

        $affected = $this->writeEmpty($this->emptyPsid(clone $orders), $rec->psid);

        $rec->update([
            'status'          => self::MATCHED,
            'matched_at'      => now(),
            'matched_rows'    => $affected,
            'last_checked_at' => now(),
        ]);
    }

    /**
     * Subukan ulit ang lahat ng waiting. Walang order pa rin at lampas 30 araw → expired.
     * @return array{matched:int, expired:int, conflicts:int}
     */
    public function retryWaiting(): array
    {
        $counts = ['matched' => 0, 'expired' => 0, 'conflicts' => 0];
        $expireBefore = now()->subDays(self::WAIT_DAYS);

        // Spec 368d: the waiting PSIDs of the company the run is for (its pages; one company: every row, the SQL as today).
        \App\Support\Company::scope(BotcakePsid::where('status', self::WAITING), 'page')->orderBy('id')->chunkById(200, function ($recs) use (&$counts, $expireBefore) {
            foreach ($recs as $rec) {
                $rec->refresh(); // baka naging conflict na dahil sa naunang record ng parehong customer
                if ($rec->status !== self::WAITING) continue;

                // Ang order ay dumarating pagkatapos ng PSID: sapat na ang ts_date mula 2 araw bago ito unang nakita.
                $since = $rec->first_seen_at?->copy()->subDays(2)->toDateString();
                $this->evaluate($rec, $since);

                if ($rec->status === self::MATCHED) {
                    $counts['matched']++;
                } elseif ($rec->status === self::CONFLICT) {
                    $counts['conflicts']++;
                } elseif ($rec->first_seen_at && $rec->first_seen_at->lt($expireBefore)) {
                    $rec->update(['status' => self::EXPIRED]);
                    $counts['expired']++;
                }
            }
        });

        return $counts;
    }

    /**
     * Reorder: ang macro_output row (huling 30 araw) na walang PSID, na ang PAGE + fb_name ay may iisang
     * PSID sa ibang row, ay kinokopyahan nito. Laktaw kapag may conflict ang customer sa botcake_psids.
     * @return int bilang ng row na nasulatan
     */
    public function copyReorders(): int
    {
        $since = now('Asia/Manila')->subDays(self::REORDER_DAYS)->toDateString();

        // Spec 368b: the orders of the company the run is for (the import job runs as its dispatcher's company).
        $customers = OrderPages::scope($this->emptyPsid(MacroOutput::query()), 'PAGE')
            ->where('ts_date', '>=', $since)
            ->whereNotNull('PAGE')->where('PAGE', '<>', '')
            ->whereNotNull('fb_name')->where('fb_name', '<>', '')
            ->select('PAGE', 'fb_name')->distinct()->get();

        $copied = 0;
        foreach ($customers as $c) {
            $page = (string) $c->PAGE;
            $name = (string) $c->fb_name;
            // Ang PSID ng isang "Facebook User" ay hindi kinokopya sa ibang "Facebook User" (spec 307).
            if (PlaceholderName::is($name)) continue;

            // Spec 368g (G2): the run's company's orders of that page and name, by order id (one company: no clause).
            $psids = OrderPages::scope(MacroOutput::where('PAGE', $page)->where('fb_name', $name), 'PAGE')
                ->whereNotNull('botcake_psid')->where('botcake_psid', '<>', '')
                ->distinct()->pluck('botcake_psid')->all();
            if (count($psids) !== 1) continue;

            if ($this->tableQuery($this->norm($page), $this->norm($name))->where('status', self::CONFLICT)->exists()) continue;

            $copied += $this->writeEmpty($this->emptyPsid(OrderPages::scope(MacroOutput::where('PAGE', $page)->where('fb_name', $name), 'PAGE'))
                ->where('ts_date', '>=', $since), $psids[0]);
        }

        return $copied;
    }

    /**
     * Writes $psid on the orders of $empty (orders with an empty botcake_psid, emptyPsid() already applied); returns how
     * many. One company: the one UPDATE as before. Spec 368h: with more than one company $empty reads macro_output_pages
     * (OrderPages::scope), which must not be read inside a locking statement (the UPDATE would lock those rows against the
     * encoders' inserts), so the ids are selected first (plain SELECT, no lock), then updated by id, WRITE_BATCH at a time,
     * with the empty check repeated in the UPDATE (as BotcakeCustomerMatcher does).
     */
    private function writeEmpty(Builder $empty, string $psid): int
    {
        if (Company::single()) return $empty->update(['botcake_psid' => $psid]);
        $ids = $empty->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $n = 0;
        foreach (array_chunk($ids, self::WRITE_BATCH) as $chunk) {
            $n += $this->emptyPsid(MacroOutput::whereKey($chunk))->update(['botcake_psid' => $psid]);
        }

        return $n;
    }

    /**
     * Burahin sa sheet ang mga row na naitala na (J imported/waiting/conflict/expired at kapareho ng record ang
     * page + pangalan + PSID + petsa). Binabasa ulit ang sheet bago burahin; header at blank J ay hindi kasama.
     * @return int bilang ng row na binura
     */
    public function cleanSheet(BotcakePsidSheet $sheet, BotcakePsidSetting $setting, string $spreadsheetId, string $sheetName): int
    {
        $rows = $sheet->readRows($spreadsheetId, $sheetName);

        $candidates = [];
        foreach ($rows as $rowNo => $row) {
            if ($rowNo < 2) continue;
            $j = $this->lower(trim((string) ($row[9] ?? '')));
            if (!in_array($j, self::DELETABLE_LABELS, true)) continue;

            $psid = $this->norm($row[2] ?? '');
            if ($psid === '') continue;
            $candidates[$rowNo] = [$this->norm($row[0] ?? ''), $this->norm($row[1] ?? ''), $psid, trim((string) ($row[3] ?? ''))];
        }
        if (empty($candidates)) return 0;

        $recorded = [];
        foreach (array_chunk(array_values(array_unique(array_column($candidates, 2))), 500) as $psids) {
            BotcakePsid::where('setting_id', $setting->id)->whereIn('psid', $psids)
                ->get(['page', 'fb_name', 'psid', 'sheet_date'])
                ->each(function ($r) use (&$recorded) {
                    $recorded[$this->key([$r->page, $r->fb_name, $r->psid, (string) $r->sheet_date])] = true;
                });
        }

        $toDelete = [];
        foreach ($candidates as $rowNo => $content) {
            if (isset($recorded[$this->key($content)])) $toDelete[] = $rowNo;
        }
        if (empty($toDelete)) return 0;

        $sheet->deleteRowRanges($spreadsheetId, $sheetName, $this->rangesBottomUp($toDelete));

        Log::info('BotcakePsid: deleted processed sheet rows', [
            'setting_id' => $setting->id,
            'deleted'    => count($toDelete),
        ]);

        return count($toDelete);
    }

    protected function key(array $parts): string
    {
        return implode("\x1F", $parts);
    }

    /**
     * Magkakatabing row → isang range; mula ibaba pataas.
     * @param int[] $rowNos
     * @return array<int, array{0:int,1:int}>
     */
    protected function rangesBottomUp(array $rowNos): array
    {
        rsort($rowNos);
        $ranges = [];
        foreach ($rowNos as $n) {
            $last = count($ranges) - 1;
            if ($last >= 0 && $ranges[$last][0] === $n + 1) {
                $ranges[$last][0] = $n;
            } else {
                $ranges[] = [$n, $n];
            }
        }
        return $ranges;
    }
}
