<?php

namespace App\Services\SiteReads\Pages\Reports;

use Illuminate\Support\Facades\Cache;

/**
 * /jnt/address's search (JntAddressController@search), moved here in spec 393 so the page and the bot's page read
 * (AddressSearchRead) use one search: every word of the query in the J&T address list (a text file, cached 12 hours by
 * its time), the first $limit matches in file order. No database.
 */
final class AddressSearch
{
    /** @return list<array{label: string, prov: string, city: string, brgy: string}> */
    public static function search(string $q, int $limit): array
    {
        $q = self::norm($q);

        if (mb_strlen($q, 'UTF-8') < 3) {
            return [];
        }

        // ✅ load + cache parsed txt
        $entries = self::entries(); // each: ['prov','city','brgy','label','search']

        $words = preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $limit = min(max($limit, 1), 200);

        $out = [];
        foreach ($entries as $e) {
            $hay = $e['search'];

            $ok = true;
            foreach ($words as $w) {
                if ($w === '') continue;
                if (mb_strpos($hay, $w, 0, 'UTF-8') === false) {
                    $ok = false; break;
                }
            }

            if ($ok) {
                $out[] = [
                    'label' => $e['label'],
                    'prov'  => $e['prov'],
                    'city'  => $e['city'],
                    'brgy'  => $e['brgy'],
                ];
                if (count($out) >= $limit) break;
            }
        }

        return $out;
    }

    private static function entries(): array
    {
        $filePath = resource_path('views/macro_output/jnt_address.txt');
        $mtime = @filemtime($filePath) ?: 0;

        $cacheKey = "jnt_addr_entries_v1_{$mtime}";

        return Cache::remember($cacheKey, now()->addHours(12), function () use ($filePath) {
            if (!is_file($filePath)) return [];

            $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            $entries = [];

            foreach ($lines as $line) {
                $line = trim((string)$line);
                if ($line === '') continue;

                $parts = array_map('trim', explode('|', $line));
                if (count($parts) !== 3) continue;

                // skip header if meron
                if (mb_strtolower($parts[0], 'UTF-8') === 'province') continue;

                [$prov, $city, $brgy] = $parts;

                if ($prov === '' || $city === '' || $brgy === '') continue;

                $label = "{$prov} {$city} {$brgy}";
                $entries[] = [
                    'prov'   => $prov,
                    'city'   => $city,
                    'brgy'   => $brgy,
                    'label'  => $label,
                    'search' => self::norm($label),
                ];
            }

            return $entries;
        });
    }

    public static function norm(string $s): string
    {
        $s = trim($s);
        $s = str_replace(["\xC2\xA0"], ' ', $s); // nbsp
        $s = mb_strtolower($s, 'UTF-8');
        // treat | - _ as spaces para flexible
        $s = preg_replace('/[|_\-]+/u', ' ', $s);
        $s = preg_replace('/\s+/u', ' ', $s);
        return trim($s);
    }
}
