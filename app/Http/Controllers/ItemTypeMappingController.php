<?php

namespace App\Http\Controllers;

use App\Models\ItemTypeMapping;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ItemTypeMappingController extends Controller
{
    /**
     * Ibang item family na ang mga row ng mga pangalang ito → i-recompute ang main item ng mga
     * araw nila (huling 90 araw) at huwag ipakita ang naka-cache na /owner/private numbers.
     * Sa queue ito (spec 289): sa loob ng request lumampas ito sa 60 s ng nginx (504) kahit na-save na
     * ang mappings. Isang pending job lang kahit sunod-sunod ang save; pinagsasama ang mga pangalan.
     */
    private function aliasesChanged(array $itemNames): void
    {
        \Illuminate\Support\Facades\Cache::forget(self::unmappedKey()); // spec 380: the company's unmapped list
        try {
            \App\Jobs\RecomputePrimaryItemsForAliases::forItemNames($itemNames);
        } catch (\Throwable $e) {
            // Naka-save na ang mappings; ang pag-queue lang ang pumalya, kaya hindi dapat masira ang sagot.
            \Illuminate\Support\Facades\Log::error('RecomputePrimaryItemsForAliases dispatch failed: ' . get_class($e) . ': ' . $e->getMessage());
        }
    }

    public const BACKGROUND_NOTE = 'Updating owner reports in the background (a few minutes).';

    /**
     * Read-only consolidated view: each item_type and ALL its mapped item_names
     * in one row. Below the table, lists every item_name sa macro_output na
     * walang mapping yet — para makita agad anong items kailangan mappingan.
     */
    public function grouped(Request $request)
    {
        // Group mappings by item_type — GROUP_CONCAT puts all item_names sa one cell. SQLite (the tests) has no ORDER BY /
        // SEPARATOR inside GROUP_CONCAT.
        $names = DB::getDriverName() === 'sqlite'
            ? "GROUP_CONCAT(item_name, ' | ')"
            : "GROUP_CONCAT(item_name ORDER BY item_name SEPARATOR ' | ')";
        $grouped = \App\Support\Company::table('item_type_mappings')
            ->selectRaw("item_type,
                         COUNT(*) as variant_count,
                         $names as item_names")
            ->groupBy('item_type')
            ->orderBy('item_type')
            ->get();

        return view('jnt.item-types-grouped', [
            'grouped'  => $grouped,
            'unmapped' => self::unmapped(),
        ]);
    }

    /**
     * Unmapped item_names — distinct sa macro_output, not in item_type_mappings. Spec 380 (A7): the current company's
     * orders only, as its mappings.
     *
     * With more than one company the list reads the company's orders through OrderPages::scopeParts (its orders with
     * a macro_output_pages row, joined, then its orders with none, by page name) and is kept per company for
     * UNMAPPED_SECONDS: a company with few mappings still reads most of its orders. A mapping write of the company
     * clears it (aliasesChanged); a new order's item name shows up to UNMAPPED_SECONDS late. One company: no cache, the
     * statement before this spec.
     */
    public static function unmapped(): \Illuminate\Support\Collection
    {
        if (\App\Support\Company::single()) return self::unmappedNow();

        return collect(\Illuminate\Support\Facades\Cache::remember(self::unmappedKey(), self::UNMAPPED_SECONDS,
            fn () => self::unmappedNow()->all()));
    }

    /** Spec 380: the cache of unmapped(), one key per company (Company::cacheSuffix(), as the nav badges). */
    public const UNMAPPED_KEY = 'item_types:unmapped';
    public const UNMAPPED_SECONDS = 600;

    public static function unmappedKey(?string $co = null): string
    {
        return self::UNMAPPED_KEY . \App\Support\Company::cacheSuffix($co);
    }

    /** The unmapped list, read now. */
    private static function unmappedNow(): \Illuminate\Support\Collection
    {
        $rows = DB::table('macro_output as mo')
            ->whereNotNull('mo.ITEM_NAME')
            ->where('mo.ITEM_NAME', '!=', '')
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                  ->from('item_type_mappings as itm')->tap(fn ($q) => \App\Support\Company::scopeHost($q, 'itm.host_scope'))
                  ->whereColumn('itm.item_name', 'mo.ITEM_NAME');
            });
        if (\App\Support\Company::single()) {
            return $rows->distinct()->orderBy('mo.ITEM_NAME')->pluck('mo.ITEM_NAME');
        }

        $parts = array_map(fn ($p) => $p->select('mo.ITEM_NAME'), \App\Services\OrderEncode\OrderPages::scopeParts($rows, 'mo.PAGE'));
        $union = array_shift($parts);
        foreach ($parts as $p) $union->union($p);

        return $union->orderBy('ITEM_NAME')->pluck('ITEM_NAME');
    }

    // ── Option 1: Paste from Sheets ─────────────────────────────────────────
    public function index(Request $request)
    {
        $search = $request->input('search');

        // Pinakabago muna (spec 260): makita agad ng staff ang kaka-upload lang.
        $query = \App\Support\Company::table('item_type_mappings')->orderByDesc('created_at')->orderByDesc('id');

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('item_type', 'LIKE', '%' . $search . '%')
                  ->orWhere('item_name', 'LIKE', '%' . $search . '%');
            });
        }

        $mappings = $query->paginate(100);

        // Build item_name → item_type map for conflict detection in JS live preview
        $existingMap = \App\Support\Company::table('item_type_mappings')
            ->pluck('item_type', 'item_name');

        return view('jnt.item-types', compact('mappings', 'search', 'existingMap'));
    }

    // ── Option 2: Inline Edit Table ─────────────────────────────────────────
    public function inline(Request $request)
    {
        $dateFrom = $request->input('date_from')
            ? Carbon::parse($request->input('date_from'), 'Asia/Manila')->startOfDay()
            : now('Asia/Manila')->subDays(29)->startOfDay();

        $dateTo = $request->input('date_to')
            ? Carbon::parse($request->input('date_to'), 'Asia/Manila')->endOfDay()
            : now('Asia/Manila')->endOfDay();

        $search = trim($request->input('search', ''));

        // All distinct item names from macro_output within date range. Spec 380 (A7): the current company's orders only.
        $itemNames = \App\Services\OrderEncode\OrderPages::scope(DB::table('macro_output'), 'PAGE')
            ->select('ITEM_NAME as item_name')
            ->whereBetween('ts_date', [$dateFrom, $dateTo])
            ->whereNotNull('ITEM_NAME')->where('ITEM_NAME', '!=', '')
            ->groupBy('ITEM_NAME')
            ->get();

        // All existing mappings keyed by item_name
        $mappings = \App\Support\Company::table('item_type_mappings')
            ->get()
            ->keyBy('item_name');

        // Merge
        $rows = $itemNames->map(function ($r) use ($mappings) {
            $mapping       = $mappings->get($r->item_name);
            $r->item_type  = $mapping?->item_type ?? null;
            $r->mapping_id = $mapping?->id ?? null;
            return $r;
        });

        // Optional search filter
        if ($search !== '') {
            $s    = mb_strtolower($search);
            $rows = $rows->filter(fn($r) =>
                str_contains(mb_strtolower($r->item_name), $s) ||
                str_contains(mb_strtolower((string) $r->item_type), $s)
            );
        }

        // Unmapped first, then sort by item_name
        $rows = $rows->sortBy(fn($r) => [
            empty($r->item_type) ? 0 : 1,
            $r->item_name,
        ])->values();

        $unmappedCount = $rows->filter(fn($r) => empty($r->item_type))->count();

        $dateFromStr = $dateFrom->toDateString();
        $dateToStr   = $dateTo->toDateString();

        return view('jnt.item-types-inline', compact('rows', 'search', 'unmappedCount', 'dateFromStr', 'dateToStr'));
    }

    // ── Save bulk (Option 1) ─────────────────────────────────────────────────
    public function save(Request $request)
    {
        $rawInput = $request->input('bulk_data');

        if (!$rawInput) {
            return back()->with('error', 'No data pasted.');
        }

        $lines = explode("\n", trim($rawInput));
        $inserted = 0;
        $updated  = 0;
        $skipped  = 0;
        $changedNames = [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') continue;

            $parts = preg_split("/\t+/", $line);
            if (count($parts) < 2) continue;

            $itemName = trim($parts[0]);
            $itemType = trim($parts[1]);

            if (!$itemName || !$itemType) continue;

            $existing = \App\Support\Company::table('item_type_mappings')->where('item_name', $itemName)->first();

            if ($existing) {
                if ($existing->item_type === $itemType) {
                    $skipped++;
                } else {
                    \App\Support\Company::table('item_type_mappings')
                        ->where('id', $existing->id)
                        ->update(['item_type' => $itemType, 'updated_at' => now()]);
                    $updated++;
                    $changedNames[] = $itemName;
                }
            } else {
                \App\Support\Company::table('item_type_mappings')->insert(\App\Support\Company::hostColumns() + [
                    'item_name'  => $itemName,
                    'item_type'  => $itemType,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $inserted++;
                $changedNames[] = $itemName;
            }
        }

        if ($inserted || $updated) {
            $this->aliasesChanged($changedNames);
        }

        $parts = [];
        if ($inserted) $parts[] = "{$inserted} inserted";
        if ($updated)  $parts[] = "{$updated} updated";
        if ($skipped)  $parts[] = "{$skipped} skipped (no change)";

        if ($inserted || $updated) {
            return back()->with('success', 'Saved. ' . implode(', ', $parts) . '. ' . self::BACKGROUND_NOTE);
        }

        return back()->with('error', implode(', ', $parts) ?: 'Nothing saved.');
    }

    // ── Save one (Option 2 inline AJAX) ─────────────────────────────────────
    public function saveOne(Request $request)
    {
        $itemName = trim($request->input('item_name', ''));
        $itemType = trim($request->input('item_type', ''));

        if (!$itemName || !$itemType) {
            return response()->json(['error' => 'item_name and item_type are required.'], 422);
        }

        $existing = \App\Support\Company::table('item_type_mappings')->where('item_name', $itemName)->first();

        if ($existing) {
            \App\Support\Company::table('item_type_mappings')
                ->where('id', $existing->id)
                ->update(['item_type' => $itemType, 'updated_at' => now()]);
        } else {
            \App\Support\Company::table('item_type_mappings')->insert(\App\Support\Company::hostColumns() + [
                'item_name'  => $itemName,
                'item_type'  => $itemType,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->aliasesChanged([$itemName]);

        return response()->json(['ok' => true, 'message' => 'Saved. ' . self::BACKGROUND_NOTE]);
    }

    // ── Delete (shared by both UIs) ──────────────────────────────────────────
    public function delete($id)
    {
        $itemName = \App\Support\Company::table('item_type_mappings')->where('id', $id)->value('item_name');
        \App\Support\Company::table('item_type_mappings')->where('id', $id)->delete();
        if ($itemName !== null) $this->aliasesChanged([$itemName]);
        return back()->with('success', 'Mapping deleted. ' . self::BACKGROUND_NOTE);
    }
}
