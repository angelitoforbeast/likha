<?php

namespace App\Services\Checker1;

use App\Http\Controllers\OwnerPrivateController;
use App\Models\MacroOutput;
use App\Services\OrderEncode\OrderPages;
use App\Support\Company;
use App\Support\StaffEvents;

/**
 * Spec 394: the Checker 1 writes (a field edit, the bulk save, Validate), moved out of MacroOutputController so the web
 * page and the signed write gateway (as the real site user) run the same code: the same row changes, logs, flags, staff
 * events and order recounts. The callers keep their own request checks; nothing here reads the request.
 */
final class Checker1Edits
{
    /** Mga field na nagbabago ng bilang ng orders / proceed / presyo ng isang page-day sa /owner/private. */
    public const ORDER_COUNT_FIELDS = ['ITEM_NAME', 'COD', 'STATUS', 'TIMESTAMP', 'PAGE'];

    /** The "edited" flag of each field (marked the first time the field changes). */
    public const EDIT_FLAGS = [
        'FULL NAME'     => 'edited_full_name',
        'PHONE NUMBER'  => 'edited_phone_number',
        'ADDRESS'       => 'edited_address',
        'PROVINCE'      => 'edited_province',
        'CITY'          => 'edited_city',
        'BARANGAY'      => 'edited_barangay',
        'ITEM_NAME'     => 'edited_item_name',
        'COD'           => 'edited_cod',
    ];

    /**
     * May binagong order field → i-recompute ang main item ng mga petsang iyon (luma at bagong
     * ts_date) at huwag nang ipakita ang naka-cache na /owner/private numbers.
     */
    public static function ordersChanged(array $dates): void
    {
        $dates = array_values(array_filter(array_map(fn($d) => $d ? substr((string)$d, 0, 10) : null, $dates)));
        if (!empty($dates)) {
            try {
                app(\App\Services\DailyPrimaryItemService::class)->recomputeDates($dates);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('daily_page_primary_item recompute after macro_output edit failed (non-fatal): ' . $e->getMessage());
            }
        }
        OwnerPrivateController::bumpCacheVersion();
        // Spec 326: ang luma at bagong ts_date lang ang babasahin ulit ng item-summary.
        \App\Services\OwnerPrivate\SummaryDays::ordersChanged($dates);
    }

    /**
     * One field of one row (the row already checked as the user's company's): the value, its log line (STATUS: the
     * status log; else the historical log), the validation flags reset, the field's edited flag, one staff event and the
     * order recount. Returns whether the value changed (nothing is written when it didn't).
     */
    public static function updateField(MacroOutput $record, string $field, string $newValue): bool
    {
        $oldValue = (string)($record->{$field} ?? '');

        $safe = function ($v) {
            $v = (string)$v;
            $v = str_replace(["\r", "\n"], ' ', $v);
            $v = str_replace('|', '/', $v);
            return trim($v);
        };

        $changed = ($newValue !== $oldValue);

        if ($changed) {
            $user = auth()->user()?->name ?? 'Unknown User';
            $timestamp = now()->format('Y-m-d H:i:s');

            $userS  = $safe($user);
            $tsS    = $safe($timestamp);
            $fieldS = $safe($field);
            $oldS   = $safe($oldValue);
            $newS   = $safe($newValue);

            if ($field === 'STATUS') {
                // ✅ status: ts|user|VALUE
                $line = "{$tsS}|{$userS}|{$newS}";

                $existing = trim((string)($record->status_logs ?? ''));
                $record->status_logs = $existing === '' ? $line : ($existing . "\n" . $line);
            } else {
                // ✅ history: ts|user|FIELD|OLD|NEW
                $line = "{$tsS}|{$userS}|{$fieldS}|{$oldS}|{$newS}";

                $existing = trim((string)($record->{'HISTORICAL LOGS'} ?? ''));
                $record->{'HISTORICAL LOGS'} = $existing === '' ? $line : ($existing . "\n" . $line);
            }

            // save updated field
            $record->{$field} = $newValue;

            // reset validation flags
            $record->validate_1   = 0;
            $record->validate_2   = 0;
            $record->item_checker = 0;

            // mark edited flags (first time only)
            if (array_key_exists($field, self::EDIT_FLAGS)) {
                $flag = self::EDIT_FLAGS[$field];
                if (!$record->{$flag}) {
                    $record->{$flag} = true;
                }
            }

            $oldDate = $record->getOriginal('ts_date');
            $record->save();

            StaffEvents::recordChecker($field === 'STATUS' ? 'checker.status' : 'checker.edit', 'checker_1', [$record->id]);

            if (in_array($field, self::ORDER_COUNT_FIELDS, true)) {
                // ts_date ay galing sa DB trigger (TIMESTAMP) → basahin ulit pagkatapos mag-save.
                self::ordersChanged([$oldDate, MacroOutput::where('id', $record->id)->value('ts_date')]);
            }
        }

        return $changed;
    }

    /**
     * The bulk save: [id => [field => value]] written as given, one staff event per changed order, the recount. Every id
     * must be a row of the user's company (with two or more companies; else 404), and no row may move to another
     * company's page. $stamp (spec 394, the gateway only): updated_at is set too, so the next write's row check sees it.
     */
    public static function bulkUpdate(array $records, bool $stamp = false): void
    {
        $countsChanged = false;
        $dates = [];
        $changed = ['checker.status' => [], 'checker.edit' => []];
        // Spec 368b: every id must be a row of the user's company, and no row may move to another company's page. With
        // one company on the server there is nothing to tell apart, so no query is added.
        if (!Company::single()) {
            $ids = array_map('intval', array_keys($records));
            $own = OrderPages::scope(MacroOutput::whereIn('id', $ids), 'PAGE')->pluck('id')->map(fn ($v) => (int) $v)->all();
            if (array_diff($ids, $own) !== []) abort(404);
        }
        foreach ($records as $fields) {
            if (is_array($fields) && array_key_exists('PAGE', $fields)) OrderPages::ensurePageName((string) $fields['PAGE']); // 368d
        }
        foreach ($records as $id => $fields) {
            $touchesCounts = is_array($fields) && array_intersect(array_keys($fields), self::ORDER_COUNT_FIELDS);
            if ($touchesCounts) $dates[] = MacroOutput::where('id', $id)->value('ts_date');
            $kind = self::bulkChangeKind($id, $fields);
            MacroOutput::where('id', $id)->update($stamp && is_array($fields) ? $fields + ['updated_at' => now()] : $fields);
            if ($kind !== null) $changed[$kind][] = $id;
            if ($touchesCounts) {
                $countsChanged = true;
                $dates[] = MacroOutput::where('id', $id)->value('ts_date');
            }
        }
        foreach ($changed as $kind => $ids) {
            StaffEvents::recordChecker($kind, 'checker_1', $ids);
        }
        if ($countsChanged) {
            self::ordersChanged($dates);
        }
    }

    /**
     * Bago i-save: checker.status kung magbabago ang STATUS, checker.edit kung ibang field lang, null kung
     * walang talagang magbabago (o wala ang row). Isang event kada order kahit maraming field ang nabago.
     */
    private static function bulkChangeKind($id, $fields): ?string
    {
        if (!is_array($fields) || !$fields) return null;
        // By id: bulkUpdate() has already refused another company's ids (spec 368b).
        $before = OrderPages::scope(MacroOutput::where('id', $id), 'PAGE')->first();
        if (!$before) return null;

        $kind = null;
        foreach ($fields as $field => $value) {
            if ((string)($before->{$field} ?? '') === (string)($value ?? '')) continue;
            if ($field === 'STATUS') return 'checker.status';
            $kind = 'checker.edit';
        }
        return $kind;
    }

    /** The ids of $ids (the user's company's) whose $flag is not $value yet. */
    public static function flagChangedIds(array $ids, string $flag, int $value): array
    {
        if (empty($ids)) return [];

        return OrderPages::scope(MacroOutput::whereIn('id', $ids), 'PAGE')
            ->where(fn ($q) => $q->whereNull($flag)->orWhere($flag, '<>', $value))
            ->pluck('id')->all();
    }

    /**
     * Validate (the page's Validate button): each row of $ids (positive ints, the user's company's; others left out)
     * checked against the J&T address list, the name and phone rules and the page company's lists; validate_2 written,
     * one staff event per order whose flag changed. The answer per row, as the page reads it.
     */
    public static function validate(array $ids): array
    {
        $filePath = resource_path('views/macro_output/jnt_address.txt');

        if (empty($ids)) {
            return []; // nothing to validate
        }

        // ✅ Hierarchy maps
        $provCityMap = [];
        $provCityBrgyMap = [];

        if (file_exists($filePath)) {
            $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

            foreach ($lines as $line) {
                $parts = array_map('trim', explode('|', $line));
                if (count($parts) !== 3) continue;
                if (strtolower($parts[0] ?? '') === 'province') continue;

                [$provRaw, $cityRaw, $brgyRaw] = $parts;

                $prov = strtolower(trim((string)$provRaw));
                $city = strtolower(trim((string)$cityRaw));
                $brgy = strtolower(trim((string)$brgyRaw));

                if ($prov === '' || $city === '' || $brgy === '') continue;

                $provCityMap[$prov][$city] = true;
                $provCityBrgyMap["{$prov}|{$city}"][$brgy] = true;
            }
        }

        // Spec 368b: another company's ids are left out (not validated, not written).
        $records = OrderPages::scope(MacroOutput::whereIn('id', $ids), 'PAGE')->get([
            'id', 'FULL NAME', 'PROVINCE', 'CITY', 'BARANGAY', 'PHONE NUMBER',
            'ADDRESS', 'fb_name', 'all_user_input', 'PAGE'
        ]);

        // phone duplicate counts within batch
        $phoneCounts = [];
        foreach ($records as $record) {
            $phone = trim((string)($record->{'PHONE NUMBER'} ?? ''));
            if ($phone !== '') $phoneCounts[$phone] = ($phoneCounts[$phone] ?? 0) + 1;
        }

        // ✅ The whitelist and blacklists of each row's page company (spec 368), read once per company.
        $lists = new \App\Services\ValidationLists();

        $results = [];
        $validIds = [];
        $invalidIds = [];

        foreach ($records as $record) {
            ['whitelist' => $whitelistSet, 'fbname' => $fbnameBlacklist, 'keyword' => $keywordBlacklist, 'addrkw' => $addressKeywordBlacklist] = $lists->forPage($record->PAGE ?? null);
            $prov  = strtolower(trim((string)($record->PROVINCE ?? '')));
            $city  = strtolower(trim((string)($record->CITY ?? '')));
            $brgy  = strtolower(trim((string)($record->BARANGAY ?? '')));
            $phone = trim((string)($record->{'PHONE NUMBER'} ?? ''));

            // hierarchy checks
            $provOk = ($prov !== '') && isset($provCityMap[$prov]);
            $cityOk = $provOk && ($city !== '') && isset($provCityMap[$prov][$city]);
            $brgyOk = $cityOk && ($brgy !== '') && isset($provCityBrgyMap["{$prov}|{$city}"][$brgy]);

            // ✅ treat BLANK as invalid too (for validate)
            $provInvalid = !$provOk;
            $cityInvalid = $provOk && !$cityOk;
            $brgyInvalid = $cityOk && !$brgyOk;

            // FULL NAME validation
            $fullName = trim((string)($record->{'FULL NAME'} ?? ''));
            $fullNameInvalid = false;

            if ($fullName === '') {
                $fullNameInvalid = true;
            } else {
                if (!preg_match("/^[\\p{L}\\.,\\-\\' ]+$/u", $fullName)) {
                    $fullNameInvalid = true;
                } elseif (!preg_match('/[A-Za-zÑñ]/u', $fullName)) {
                    $fullNameInvalid = true;
                }
            }

            // PHONE validation
            $phoneInvalid = false;
            if ($phone === '') {
                $phoneInvalid = true;
            } elseif (!preg_match('/^9\d{9}$/', $phone)) {
                $phoneInvalid = true;
            } elseif ($phone === '9123456789') {
                $phoneInvalid = true;
            } elseif (($phoneCounts[$phone] ?? 0) > 1 && !isset($whitelistSet[$phone])) {
                $phoneInvalid = true;
            }

            // ✅ Check if this phone is whitelisted (for UI indicator)
            $isWhitelisted = isset($whitelistSet[$phone]);

            // ✅ FB Name blacklist check (case-insensitive)
            $fbName = mb_strtolower(trim((string)($record->fb_name ?? '')));
            $fbNameBlacklisted = false;
            if ($fbName !== '' && in_array($fbName, $fbnameBlacklist, true)) {
                $fbNameBlacklisted = true;
            }

            // ✅ Keyword blacklist check (case-insensitive, partial match on all_user_input)
            $allUserInput = mb_strtolower((string)($record->all_user_input ?? ''));
            $keywordBlacklisted = false;
            $matchedKeyword = null;
            foreach ($keywordBlacklist as $kw) {
                if (str_contains($allUserInput, $kw)) {
                    $keywordBlacklisted = true;
                    $matchedKeyword = $kw;
                    break;
                }
            }

            // ✅ ADDRESS (Line 1) check — blangko = invalid, O may blacklisted keyword (partial, case-insensitive)
            $addressVal = trim((string)($record->ADDRESS ?? ''));
            $addressInvalid = false;
            if ($addressVal === '') {
                $addressInvalid = true;
            } else {
                $addrLower = mb_strtolower($addressVal);
                foreach ($addressKeywordBlacklist as $akw) {
                    if (str_contains($addrLower, $akw)) { $addressInvalid = true; break; }
                }
            }

            $invalidFields = array_filter([
                'FULL NAME'    => $fullNameInvalid || $fbNameBlacklisted,
                'PROVINCE'     => $provInvalid,
                'CITY'         => $cityInvalid,
                'BARANGAY'     => $brgyInvalid,
                'PHONE NUMBER' => $phoneInvalid,
                'ADDRESS'      => $addressInvalid,
            ]);

            // If keyword blacklisted, flag the all_user_input column
            if ($keywordBlacklisted) {
                $invalidFields['ALL_USER_INPUT'] = true;
            }

            $isValid = empty($invalidFields);

            if ($isValid) $validIds[] = (int)$record->id;
            else $invalidIds[] = (int)$record->id;

            $results[] = [
                'id' => $record->id,
                'invalid_fields' => $invalidFields,
                'validate_2' => $isValid ? 1 : 0,
                'phone_whitelisted' => $isWhitelisted,
                'fbname_blacklisted' => $fbNameBlacklisted,
                'keyword_blacklisted' => $keywordBlacklisted,
                'matched_keyword' => $matchedKeyword,
            ];
        }

        // ✅ Update DB flags
        $flagChanged = array_merge(self::flagChangedIds($validIds, 'validate_2', 1), self::flagChangedIds($invalidIds, 'validate_2', 0));
        if (!empty($validIds)) {
            MacroOutput::whereIn('id', $validIds)->update(['validate_2' => 1]);
        }
        if (!empty($invalidIds)) {
            MacroOutput::whereIn('id', $invalidIds)->update(['validate_2' => 0]);
        }
        StaffEvents::recordChecker('checker.validate', 'checker_1', $flagChanged);

        return $results;
    }
}
