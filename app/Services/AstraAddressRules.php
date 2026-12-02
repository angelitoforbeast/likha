<?php

namespace App\Services;

/**
 * Ang PASYA ni Astra sa isang row: mula sa sagot ng model hanggang sa anim na field, STATUS,
 * APP SCRIPT CHECKER at ang isang linya ng AI ANALYZE.
 *
 * Pure: walang database, walang HTTP, walang orasan, walang log. Ang tanging labasan ay ang `$gate`
 * na ibinibigay ng tumatawag (ang Validate rules, na nagbabasa ng database), kaya ang parehong pasya
 * ay maaaring ulitin sa nakaimbak na sagot nang walang isinusulat.
 *
 * Ang sagot ng model, ang chat, ang history at ang CXD ay galing sa labas (hindi pinagkakatiwalaan):
 * data lang ang mga ito rito, hindi kailanman utos.
 */
class AstraAddressRules
{
    /** Hanggang ilang character ng Pancake history ang isinasama (ang pinakabago ang mahalaga). */
    public const HISTORY_MAX = 7000;
    /** Pinakamahabang city, barangay o province ng form na imamapa ng program; ang mas mahaba ay hindi pangalan ng lugar. */
    public const FORM_PLACE_MAX = 120;
    /** Pinakamahabang value ng form sa isang linya ng block. */
    public const BLOCK_VALUE_MAX = 250;
    /**
     * Ang marka ng code ng sariling check (spec 347): ang AI ANALYZE ay nagsisimula sa "⚠ <code> (own check) · ". Binabasa ito ng
     * LiveOrder, na may sariling kopya: ang lumang klase ng isa ay puwedeng kasama ng bago ng isa sa iisang worker.
     */
    private const OWN_CHECK_MARK = ' (own check)';

    /**
     * $in:
     *   rules           'old' | 'new' — alin sa dalawang set ng rules. Sa `new`: kapag walang buong line ang model,
     *                   ang program ang nagmamapa ng form sa list; ang guard ay tumatanggap ng halos-tugma; ang cancel,
     *                   ang inquiry at ang kaparehong phone ay hindi na humahawak ng buong row; at ang flag ng model na
     *                   "walang nakita sa list" ay hindi humahawak kapag ang program ang nakahanap at kumpirmado sa text.
     *   answer          ang na-parse na sagot: form, jnt, intent, issues, needs_human, human_reason, human_kind, confidence, evidence
     *   row             ang anim na field ng row gaya ng nabasa (naka-trim)
     *   chat, history, customer_blocks   ang tatlong text na tinitingnan ng guard
     *   maps            ang J&T list (MacroChecker::loadAddressMaps)
     *   list_crc        check number ng list file
     *   web_first       (bagong rules lang) true = web search muna: binabasa ang brgy_source / web_basis ng sagot, ang
     *                   barangay na galing sa web ay isinusulat pero hindi PROCEED, at hawak ang dalawang magkaibang line
     *   web_proceed     '0' | 'official' | 'several' | 'single' — ang pinakamahinang basehan ng barangay na galing sa web
     *                   na pwedeng mag-PROCEED
     *   web_forced      napilit ba ang web search sa unang round (para sa log lang)
     *   line_code       (spec 322 live) ang address line ay code ng checker: walang tunay na line = ang lugar + "Address Line",
     *                   hindi TO FIX
     *   line_by_model   (spec 322 live) ang line ng row ay galing sa malakas na model ng encode: hindi ito pinapalitan ng form ni Astra
     * $gate: fn (array $final, bool $checkDuplicatePhone): ['hard' => [...], 'soft' => [...]]
     * $placeUntouched: (spec 347) fn (): bool — hindi ba ginalaw ng staff ang lugar ng row, hanggang ngayon? Tinatawag nang isang
     *                  beses lang, at kapag papalitan lang ng sariling check ang TO FIX. Wala nito = walang sariling check.
     */
    public static function decide(array $in, callable $gate, ?callable $placeUntouched = null): array
    {
        $rules  = ($in['rules'] ?? 'old') === 'new' ? 'new' : 'old';
        $ai     = (array) $in['answer'];
        $form   = (array) $ai['form'];
        $row    = (array) $in['row'];
        $maps   = (array) $in['maps'];
        $chat   = (string) $in['chat'];
        $history = (string) $in['history'];
        $customerBlocks = (string) $in['customer_blocks'];
        $evidence = [];
        $lineCode    = !empty($in['line_code']);
        $lineByModel = $lineCode && !empty($in['line_by_model']);
        // Web search muna (mode `2` ng switch): bagong rules lang. Ang dalawang salita ng sagot ay nakapirmi; anumang iba = `none`.
        $webFirst   = $rules === 'new' && !empty($in['web_first']);
        $brgySource = ($webFirst && in_array($ai['brgy_source'] ?? null, ['customer', 'web', 'none'], true)) ? $ai['brgy_source'] : 'none';
        $webBasis   = ($webFirst && in_array($ai['web_basis'] ?? null, ['official', 'several', 'single', 'none'], true)) ? $ai['web_basis'] : 'none';

        // Ang dahilan at ang mga issue ng model ay napupunta sa note at sa Check line ng block: isang linya lang bawat isa,
        // para walang line break ng model na makagawa ng pekeng hangganan ng block (na babasahin bilang text ng customer).
        if ($rules === 'new') {
            $ai['human_reason'] = self::oneLine((string) $ai['human_reason'], 300);
            $ai['issues']       = array_map(fn ($i) => self::oneLine((string) $i, 160), (array) $ai['issues']);
        }

        // Ang sariling flag ng model, bago ito patungan ng guard o ng no-line rule sa ibaba.
        $modelNeedsHuman = (bool) $ai['needs_human'];

        // ── J&T labels: PHP ang nagpapatunay na nasa list talaga ang pinili ng AI ──
        [$prov, $city, $brgy, $listNote, $listLines] = self::validateJnt((array) $ai['jnt'], $maps);
        foreach ($listLines as $line) $evidence[] = $line;
        if ($listNote !== '') $evidence[] = 'LIST: ' . $listNote;
        else $evidence[] = 'LIST: ' . $prov . ' | ' . $city . ' | ' . $brgy;
        // Ang salitang ito ay kung SAAN galing ang line (model, program, wala) — hindi kung naisulat ang barangay:
        // ang line na ibinagsak ng guard ay `model` / `program_map` pa rin, at ang salita ng guard ang nagsasabi ng natira.
        $labelSource = ($prov !== null && $city !== null && $brgy !== null) ? 'model' : 'none';
        // Ang bahagi ng line na ang model mismo ang nagbigay nang tama (province, o province at city).
        [$modelProv, $modelCity] = [$prov, $city];

        // Walang buong line ang model: ang program ang nagmamapa ng sariling form ni Astra sa list (mapper ng classic checker).
        // Buong line o wala: ang city na namapa ay hindi isinusulat nang walang barangay; ang bahaging tama ng line ng model
        // ay nananatili gaya ng dati.
        if ($rules === 'new' && $labelSource === 'none') {
            [$mapped, $mapNote] = self::mapForm($form, (string) $ai['confidence'], $maps, $prov, $city);
            if ($mapped !== null) {
                [$prov, $city, $brgy] = $mapped;
                $labelSource = 'program_map';
                $listNote    = '';
                $evidence[]  = 'MAP: ' . $mapNote . ' · barangay → ' . $brgy;
            } elseif ($mapNote !== '') {
                $evidence[] = 'MAP: ' . $mapNote . ' → walang line';
                $listNote   = ($listNote !== '' ? $listNote . ' · ' : '') . 'form: ' . $mapNote;
            }
        }

        // Web search muna: kapag may buong line ang model AT kaya ring imapa ng program ang form nang mag-isa, dapat iisang
        // city at barangay ang dalawa. Magkaiba = hindi alam kung alin ang tama, kaya tao ang pipili.
        $twoLines = false;
        if ($webFirst && $labelSource === 'model') {
            [$own] = self::mapForm($form, (string) $ai['confidence'], $maps, null, null);
            if ($own !== null && ($own[1] !== $city || $own[2] !== $brgy)) {
                $twoLines = true;
                $evidence[] = 'LINES: dalawang magkaibang line — model: ' . $city . ' | ' . $brgy . ' · program: ' . $own[1] . ' | ' . $own[2] . ' → tao';
                $ai['needs_human'] = true;
                if ($ai['human_reason'] === '') $ai['human_reason'] = 'dalawang magkaibang line (model: ' . $brgy . ', program: ' . $own[2] . ')';
            }
        }

        // GUARD: barangay na HINDI binanggit ng customer (hinula mula sa landmark/web/katabing listing) →
        // tatanggapin lang kung "high" ang confidence; kung hindi, hindi isusulat at tao ang bahala.
        $guard = ['ran' => $brgy !== null, 'result' => 'not_run', 'score' => 0];
        // Web search muna: ang barangay na wala sa sulat ng customer at sinabi ng model na galing sa web. Hindi ito
        // kinukumpirma ng confidence ng model at hindi rin ibinabagsak: isinusulat ito para kumpirmahin ng tao.
        $webFound = false;
        if ($brgy !== null) {
            $hay = $chat . "\n" . $history . "\n" . $customerBlocks;
            if ($rules === 'new') {
                $found  = self::confirmedByText($brgy, (string) $city, (string) $prov, (string) $form['brgy'], [$chat, $history, $customerBlocks], $maps);
                $inChat = $found['result'] !== 'none';
                $webFound = $webFirst && !$inChat && $brgySource === 'web';
                $guard['result'] = $inChat ? $found['result'] : ($webFound ? 'web_found' : ($ai['confidence'] !== 'high' ? 'none' : 'exempt_high_confidence'));
                $guard['score']  = $found['score'];
                if ($found['result'] === 'near') $evidence[] = 'GUARD: barangay "' . $brgy . '" near match (' . $found['score'] . ')';
            } else {
                $inChat = self::mentions($hay, $brgy) || ($form['brgy'] !== '' && self::mentions($hay, $form['brgy']));
                $guard['result'] = $inChat ? 'confirmed' : ($ai['confidence'] !== 'high' ? 'none' : 'exempt_high_confidence');
            }
            if ($webFound) {
                $evidence[] = 'GUARD: barangay "' . $brgy . '" galing sa web search (' . $webBasis . ', ' . $ai['confidence'] . '), hindi sinabi ng customer → isinulat, kukumpirmahin';
            } elseif (!$inChat && $ai['confidence'] !== 'high') {
                $evidence[] = 'GUARD: barangay "' . $brgy . '" hindi sinabi ng customer (hinula, ' . $ai['confidence'] . ') → hindi isinulat, tao';
                $ai['issues'][]   = 'Barangay ' . $brgy . ' ay hinula lang mula sa landmark/web (' . $ai['confidence'] . ' confidence), hindi sinabi ng customer';
                $ai['needs_human'] = true;
                if ($ai['human_reason'] === '') $ai['human_reason'] = 'kumpirmahin ang barangay (' . $brgy . '?)';
                $brgy = null;
                // Buong line lang ang isinusulat ng program: ang province at city na ito ang nagmapa ay hindi maiiwan nang
                // walang barangay (ang kalahating address ay mukhang na-check na). Ang tamang bahagi ng line ng model ay nananatili.
                if ($labelSource === 'program_map') [$prov, $city] = [$modelProv, $modelCity];
            } elseif (!$inChat) {
                $evidence[] = 'GUARD: barangay "' . $brgy . '" hinula mula sa landmark/web, tinanggap dahil high confidence';
            }
        }

        // Ang sariling flag ng model ay humahawak ng row, MALIBAN kung ang tanging dahilan nito ay walang nakita sa list,
        // ang program ang nakahanap ng line, at ang barangay ay kumpirmado ng mismong text ng customer (hindi ng exemption
        // ng high confidence). Ang dahilan ng model ay nananatili sa evidence, pero hindi na ito hold.
        if ($rules === 'new' && $modelNeedsHuman && ($ai['human_kind'] ?? '') === 'label_not_found'
            && $labelSource === 'program_map' && in_array($guard['result'], ['phrase', 'compact', 'near'], true)) {
            $evidence[] = 'FLAG: needs_human ng model (walang nakita sa list) — hindi na hawak: namapa ng program ang line at kumpirmado sa text ng customer'
                . ($ai['human_reason'] !== '' ? ' · sabi ng model: ' . self::oneLine($ai['human_reason'], 300) : '');
            $ai['needs_human']  = false;
            $ai['human_reason'] = '';
        }

        // ── 4. Anim na field ─────────────────────────────────────────────
        $updates = [];
        $name = self::cleanName((string) $form['name']);
        if ($name !== '' && $name !== $row['FULL NAME']) $updates['FULL NAME'] = $name;

        $phoneRaw = trim((string) $form['phone']);
        $phone    = self::normalizePhone($phoneRaw);
        $phoneOk  = $phone !== null && preg_match('/^9\d{9}$/', $phone) === 1;
        if ($phoneOk && $phone !== $row['PHONE NUMBER']) $updates['PHONE NUMBER'] = $phone;

        $composed = self::composeAddressResult($form);
        $addr = $composed['address'];
        // Spec 313: ang landmark na walang puwang ay hindi idinudugtong at buo ang address line; nakatala kung bakit wala.
        if ($composed['result'] === 'no_room') $evidence[] = 'ADDRESS: landmark no_room — buo ang address line, walang landmark';
        // Ang hindi tunay na address line mula sa form ("Address:", ".", ang lugar lang kapag "fix" ang setting) ay hindi isinusulat (spec 312).
        if ($addr !== '' && !AddressLine::isReal($addr, (string) ($form['brgy'] ?? ''), (string) ($form['city'] ?? ''), (string) ($form['province'] ?? ''))) $addr = '';
        // Spec 322: ang line ng malakas na model ay nananatili (si Astra ay para sa lugar, hindi sa kalye ng customer).
        if ($addr !== '' && $addr !== $row['ADDRESS'] && !$lineByModel) $updates['ADDRESS'] = $addr;

        foreach (['PROVINCE' => $prov, 'CITY' => $city, 'BARANGAY' => $brgy] as $col => $val) {
            if ($val !== null && $val !== $row[$col]) $updates[$col] = $val;
        }
        $final = [];
        foreach (['FULL NAME', 'PHONE NUMBER', 'ADDRESS', 'PROVINCE', 'CITY', 'BARANGAY'] as $col) {
            $final[$col] = (string) ($updates[$col] ?? $row[$col]);
        }

        // ── 5. CHECK — PHP ang huling salita ─────────────────────────────
        $issues = $ai['issues'];
        if (!$phoneOk) {
            $digits = preg_replace('/\D+/', '', $phoneRaw) ?? '';
            $issues[] = 'Phone: ' . ($phoneRaw === '' ? 'wala sa chat' : $phoneRaw . ' (' . strlen($digits) . ' digit, dapat 10 na nagsisimula sa 9)');
        }
        $issues = array_values(array_unique(array_filter(array_map('trim', $issues))));

        $astraDecided = ($prov !== null && $city !== null && $brgy !== null);
        if ($astraDecided) {
            $verdict = [
                'province_ok' => $final['PROVINCE'] !== '',
                'city_ok'     => $final['CITY'] !== '',
                'barangay_ok' => $final['BARANGAY'] !== '',
                'evidence'    => 'J&T labels mula sa list',
            ];
        } else {
            // Walang (kumpletong) J&T label si Astra. Kung may laman na ang row (hal. scope = lahat ng walang STATUS),
            // huwag sabihing "Full Address" — i-verify ang EXISTING sa list; hindi ito PROCEED dahil hindi nakumpirma (TO FIX).
            [$eP, $eC, $eB, , $existingLines] = self::validateJnt(['province' => $final['PROVINCE'], 'city' => $final['CITY'], 'barangay' => $final['BARANGAY']], $maps);
            foreach ($existingLines as $line) $evidence[] = $line;
            $verdict = [
                'province_ok' => $eP !== null,
                'city_ok'     => $eC !== null,
                'barangay_ok' => $eB !== null,
                'evidence'    => 'Astra walang J&T label; existing values na-check sa list' . ($listNote !== '' ? ' — ' . $listNote : ''),
            ];
            $ai['needs_human'] = true;
            if ($ai['human_reason'] === '') $ai['human_reason'] = 'hindi matukoy ni Astra ang J&T label' . ($listNote !== '' ? ' (' . $listNote . ')' : '') . '; hindi nakumpirma ang existing na address';
            $evidence[] = 'CHECK: existing prov/city/brgy vs list → ' . ($eP ? '✅' : '❌') . ' ' . ($eC ? '✅' : '❌') . ' ' . ($eB ? '✅' : '❌') . ' (hindi nakumpirma ni Astra → tao)';
        }
        $statusCode = (new MacroChecker())->computeStatusCode($verdict);
        $allFilled  = count(array_filter($final, fn ($v) => trim($v) !== '')) === 6;
        // Ang cancel at ang inquiry ay may sariling code. Sa lumang rules hawak nila ang row at hindi tumatakbo ang gate;
        // sa bagong rules hindi na sila hold (ang `unclear` at anumang ibang salita ay hold pa rin) at tumatakbo ang gate.
        $intentCode  = ['cancel' => 'CANCEL?', 'inquiry_only' => 'INQUIRY?'][$ai['intent']] ?? null;
        $heldAsToday = $ai['needs_human'] || $ai['intent'] !== 'order';
        $needsHuman  = $rules === 'new' ? ($ai['needs_human'] || ($ai['intent'] !== 'order' && $intentCode === null)) : $heldAsToday;

        // Ang barangay na galing sa web ay PROCEED lang kapag pinapayagan ng setting ang basehan nito; kung hindi, ito ang
        // huling harang: tinitingnan pagkatapos ng lahat ng iba, kaya ang code na "Barangay" ay para lang sa row na ito na
        // lang ang natitirang hadlang.
        $webProceed = in_array($in['web_proceed'] ?? '0', ['official', 'several', 'single'], true) ? $in['web_proceed'] : '0';
        $webHold    = $webFound && !self::webMayProceed($webBasis, (string) $ai['confidence'], $webProceed);
        $webOnly    = false;

        $gateResult = ['hard' => [], 'soft' => []];
        $proceed = false;
        $own = null; // ang sariling check (spec 347), kapag ito ang nagbigay ng code
        $code = $intentCode ?? $statusCode;
        // Spec 312: walang PROCEED kapag walang tunay na address line (blangko, label, simbolo; lugar lang kapag "fix" ang setting): TO FIX na may
        // dahilan, kahit ✅ ang lugar, at walang gate na tinatawag.
        $addrReal = AddressLine::isReal($final['ADDRESS'], $final['BARANGAY'], $final['CITY'], $final['PROVINCE']);
        if ($statusCode === '✅' && ($allFilled || !$addrReal) && ($intentCode === null || $rules === 'new')) {
            // Bagong rules: hindi tinatanong ang kaparehong phone sa parehong petsa (ang Validate ang huhuli nito).
            $gateResult = $addrReal ? $gate($final, $rules !== 'new') : ['hard' => [AddressLandmark::NO_ADDRESS_LINE], 'soft' => []];
            $fail = null;
            if (!$addrReal)                        $fail = [$lineCode ? AddressLineCode::with($statusCode, true) : 'TO FIX', AddressLandmark::NO_ADDRESS_LINE];
            elseif ($needsHuman) {
                // Spec 347: hindi napagpasyahan ni Astra ang lugar, kaya ang lugar na nabasa niya (hindi ang nasa row) ang nagsasabi
                // kung aling bahagi ang mali. Huli ang callback: nagbabasa lang ito kapag may papalitang TO FIX.
                if ($placeUntouched !== null && !$astraDecided && !$twoLines && $ai['intent'] === 'order') {
                    $own = self::ownCheck($form, [$chat, $history, $customerBlocks], $maps, $modelProv, $modelCity);
                    if ($own !== null && !$placeUntouched()) $own = null;
                }
                $fail = [$own['code'] ?? 'TO FIX', 'Astra: ' . ($ai['human_reason'] ?: 'kailangan ng tao')];
            } elseif (!empty($gateResult['hard']))   $fail = ['TO FIX', implode('; ', $gateResult['hard'])];
            elseif (!empty($gateResult['soft']))   $fail = ['TO FIX - SHOP DETAILS', implode('; ', $gateResult['soft'])];
            elseif ($webHold) {
                $fail    = ['Barangay', 'barangay mula sa web search (' . $webBasis . '), kukumpirmahin ng tao'];
                $webOnly = true;
            }
            if ($fail === null) {
                $proceed = true; $updates['STATUS'] = 'PROCEED'; $code = $statusCode;
            } else {
                // Ang cancel o inquiry na hindi pumasa ay nananatili sa sarili nitong code; ang dahilan ay nasa evidence.
                if ($intentCode === null) $code = $fail[0];
                $evidence[] = 'GATE: ' . $fail[0] . ' — ' . $fail[1];
                // Mga nakapirming salita lang: walang text ng customer o ng model.
                if ($own !== null) {
                    $evidence[] = 'OWN CHECK: lugar na nabasa ni Astra vs list at text ng customer (hiwalay sa check ng lugar ng row) → province '
                        . ($own['province_ok'] ? '✅' : '❌') . ' · city ' . ($own['city_ok'] ? '✅' : '❌') . ' · barangay ' . ($own['barangay_ok'] ? '✅' : '❌') . ' → ' . $own['code'];
                }
            }
        } elseif ($intentCode === null && $needsHuman && $ai['human_reason'] !== '') {
            $evidence[] = 'HUMAN: ' . $ai['human_reason'];
        }
        // Spec 322: ang maling lugar na wala ring tunay na line ay ang lugar + "Address Line" (ang cancel at inquiry ay may sariling code).
        if ($lineCode && !$addrReal && !$proceed && $intentCode === null) $code = AddressLineCode::with($statusCode, true);
        $updates['APP SCRIPT CHECKER'] = mb_substr($code, 0, 60);

        // Isang linya para sa checker_1 (AI ANALYZE — existing column)
        // ($shown = ang nasa unahan; ang $last ay nasa dulo lang kapag iba rito)
        $note = fn (string $shown, string $last): string => ($shown === '✅' ? '✅ ' : '⚠ ' . $shown . ' · ')
            . ($astraDecided
                ? $prov . ' / ' . $city . ' / ' . $brgy
                : (($final['PROVINCE'] !== '' && $final['CITY'] !== '' && $final['BARANGAY'] !== '')
                    ? $final['PROVINCE'] . ' / ' . $final['CITY'] . ' / ' . $final['BARANGAY'] . ' (existing, hindi nakumpirma ni Astra)'
                    : 'J&T: ' . ($listNote !== '' ? $listNote : 'hindi matukoy')))
            . ($issues ? ' · ⚠ ' . implode(' · ', $issues) : '')
            . (!$proceed && $heldAsToday && $ai['human_reason'] !== '' ? ' · 👤 ' . $ai['human_reason'] : '')
            . ($proceed ? ($intentCode !== null ? ' · ' . $intentCode : '') . ' · PROCEED' : ($last !== $shown ? ' · ' . $last : ''));
        // Spec 347: ang code ng sariling check, at ang marka nito, ay nasa unahan ng AI ANALYZE. Ang nasa CXD ay ang note na gaya ng dati (TO FIX),
        // dahil binabasa ng ibang code ang CXD. Kapag hindi galing sa sariling check ang code, iisa ang dalawa.
        $marked  = $own === null ? null : $own['code'] . self::OWN_CHECK_MARK;
        $summary = $marked === null ? $note($statusCode, $code) : $note($marked, $marked);
        // Ang barangay na galing sa web ay laging may marka sa linya ng tao: sa unahan kapag naghihintay ito ng kumpirmasyon,
        // sa dulo kapag pinayagan ng setting na mag-PROCEED.
        if ($webFound) {
            $summary = $proceed
                ? $summary . ' · barangay from web search (' . $webBasis . ')'
                : 'WEB: barangay from web search (' . $webBasis . '), confirm · ' . $summary;
            if ($proceed) $evidence[] = 'WEB: barangay mula sa web search (' . $webBasis . ') → PROCEED, pinayagan ng setting (' . $webProceed . ')';
        }
        $updates['AI ANALYZE'] = mb_substr($summary, 0, 2000);

        return [
            'updates'      => $updates,           // anim na field, STATUS, APP SCRIPT CHECKER, AI ANALYZE (walang CXD)
            'final'        => $final,
            'verdict'      => $verdict,
            'status_code'  => $statusCode,
            'code'         => $code,
            'all_filled'   => $allFilled,
            'gate'         => $gateResult,
            'proceed'      => $proceed,
            'summary'      => $summary,
            'evidence'     => $evidence,
            'line'         => ($prov && $city && $brgy) ? [$prov, $city, $brgy] : null,
            'list_note'    => $listNote,
            'check_issues' => $issues,            // mga issue ng sagot + ng phone, walang ulit
            // Ang mga bahagi ng sagot na binago ng rules, gaya ng iniimbak sa trace
            'issues'       => $ai['issues'],
            'needs_human'  => $ai['needs_human'],
            'human_reason' => $ai['human_reason'],
            'needs_human_effective' => $needsHuman,
            // Para sa replay: booleans, integers at nakapirming salita LANG — walang text ng customer o ng model.
            'replay'       => [
                'rules'             => $rules,
                'model_needs_human' => $modelNeedsHuman,
                'model_human_kind'  => ($rules === 'new' && in_array($ai['human_kind'] ?? '', ['label_not_found', 'other'], true)) ? $ai['human_kind'] : 'none',
                'model_intent'      => in_array($ai['intent'], ['order', 'cancel', 'inquiry_only', 'unclear'], true) ? $ai['intent'] : 'order',
                'label_source'      => $labelSource,
                'guard'             => $guard,
                'hay_chars'         => ['chat' => mb_strlen($chat), 'history' => mb_strlen($history), 'cxd' => mb_strlen($customerBlocks)],
                'dup_phone_checked' => $rules !== 'new',
                'list_crc'          => (int) ($in['list_crc'] ?? 0),
            ] + ($webFirst ? [
                'web_first'   => true,
                'web_forced'  => (bool) ($in['web_forced'] ?? false),
                'brgy_source' => $brgySource,
                'web_basis'   => $webBasis,
                'confidence'  => in_array($ai['confidence'], ['high', 'medium', 'low'], true) ? $ai['confidence'] : 'low',
                'web_found'   => $webFound,
                // Ang barangay na galing sa web na lang ang natitirang hadlang ng row.
                'web_only_obstacle' => $webOnly,
                'web_proceed' => $webProceed,
                'two_lines'   => $twoLines,
            ] : []),
        ] + ($own !== null ? ['own_check' => $own, 'cxd_summary' => $note($statusCode, 'TO FIX')] : []); // kapag ang sariling check lang ang nagbigay ng code (spec 347)
    }

    /**
     * Spec 347: ang lugar na nabasa ni Astra (ang form) laban sa list at sa text ng customer, gamit ang parehong mapper at
     * matcher ng mapForm(). Kumpirmado ang barangay kapag sapat ang ALINMAN sa dalawang text check ng guard (confirmedByText o
     * mentions), sa dalawang rules: hindi na itinatanong ang naibigay na ng customer. Walang confidence dito: hindi ito nagsusulat
     * ng lugar, at ang high confidence lang ay hindi kumpirmasyon. Ang lugar ng row at ang dating code ay hindi binabasa.
     * Ang unang mali ang code, gaya ng Validate: province, saka city, saka barangay. Null (TO FIX, gaya ng dati) kapag hindi
     * alam kung aling bahagi ang mali, o kapag pasado ang lahat pero hindi pa rin nakumpirma ni Astra.
     *
     * @param array $sources ang chat, ang history at ang mga block ng customer, gaya ng sa guard
     * @return array{province_ok: bool, city_ok: bool, barangay_ok: bool, code: string}|null
     */
    private static function ownCheck(array $form, array $sources, array $maps, ?string $modelProv, ?string $modelCity): ?array
    {
        $c = trim((string) ($form['city'] ?? '')); $b = trim((string) ($form['brgy'] ?? '')); $p = trim((string) ($form['province'] ?? ''));
        foreach ([$c, $b, $p] as $v) if (mb_strlen($v, 'UTF-8') > self::FORM_PLACE_MAX) return null;

        $mc    = new MacroChecker();
        $place = self::mapPlace($c, $p, $maps, $modelProv, $modelCity);
        if ($place['result'] === 'unclear') return null;
        if ($place['result'] === 'none') {
            $prov = $p === '' ? null : ($mc->provinceLabelFromList($p, $maps) ?? self::looseProvince($p, $maps, $mc));
            if (self::noCityConflicts($c, $prov, $maps, $modelProv, $modelCity)) return null;
            $verdict = ['province_ok' => $prov !== null, 'city_ok' => false, 'barangay_ok' => false];
        } else {
            [$prov, $city] = [$place['province'], $place['city']];
            $label = self::barangayOf($b, $prov, $city, $maps, $mc);
            $text  = implode("\n", $sources);
            $said  = $label !== null && (self::confirmedByText($label, $city, $prov, $b, $sources, $maps)['result'] !== 'none'
                || self::mentions($text, $label) || self::mentions($text, $b));
            $verdict = ['province_ok' => true, 'city_ok' => true, 'barangay_ok' => $said];
        }
        $code = $mc->computeStatusCode($verdict);

        return $code === '✅' ? null : $verdict + ['code' => $code];
    }

    /**
     * Pwede bang mag-PROCEED ang barangay na galing sa web? $setting = ang pinakamahinang basehang pinapayagan
     * (`official` > `several` > `single`; `0` = hindi kailanman). Ang basehang `none` at ang low confidence ay hindi
     * kailanman: ang walang source at ang hula ng model mismo ay hindi sapat para sa parcel na walang titingin.
     */
    public static function webMayProceed(string $basis, string $confidence, string $setting): bool
    {
        $rank = ['single' => 1, 'several' => 2, 'official' => 3];

        return isset($rank[$basis], $rank[$setting]) && $confidence !== 'low' && $rank[$basis] >= $rank[$setting];
    }

    /**
     * Walang city ang form, o walang tumugma rito: may salungat ba, kaya hindi alam kung aling bahagi ang mali? Ang line ni Astra
     * na may city, o may province na hindi siyang province ng form (pati kapag blangko o wala sa list ang sa form); o ang mga
     * bahagi ng city na may kuwit ("Novaliches, Cebu City") na salungat sa isa't isa o sa province ng form, sa parehong
     * mga check ng mapPlace(). Ang bahaging hindi mabasa ay hindi salungat. Hindi na tinatanong ang city nang walang province: sa
     * mapResolvedToList, ang province ay nagdaragdag o pumipili lang ng kandidato, kaya wala ring makikita nang wala ito.
     */
    private static function noCityConflicts(string $city, ?string $prov, array $maps, ?string $modelProv, ?string $modelCity): bool
    {
        if ($modelCity !== null || ($modelProv !== null && $modelProv !== $prov)) return true;

        $mc    = new MacroChecker();
        $parts = str_contains($city, ',') ? array_map('trim', explode(',', $city)) : [];
        [$partProv, $partCity] = [null, null];
        foreach ($parts as $part) {
            $asProv = $mc->provinceLabelFromList($part, $maps) ?? self::looseProvince($part, $maps, $mc);
            if ($asProv !== null) {
                if (($prov ?? $asProv) !== $asProv || ($partProv ?? $asProv) !== $asProv) return true;
                $partProv = $asProv;
                continue;
            }
            $place = self::mapPlace($part, $prov ?? '', $maps, $partProv, $partCity);
            if ($place['result'] === 'unclear') return true;
            if ($place['result'] !== 'one') continue;
            // Dito, walang lusot ng filing (Cebu City sa Metro Manila): ang ibang province ay salungat.
            if ($prov !== null && $place['province'] !== $prov) return true;
            [$partProv, $partCity] = [$place['province'], $place['city']];
        }

        return false;
    }

    /**
     * Ang line mula sa sariling form ni Astra, gamit ang mapper at ang barangay matcher ng classic checker (parehong pure).
     * [line o null, note]. May line LANG kapag: iisa ang city sa list; ang city na isinulat nang walang "city" ay iyon pa
     * rin kapag dinagdagan ng "City" ("Naga" → bayan sa Zamboanga Sibugay o Naga City sa Camarines Sur? hindi alam → tao);
     * iisa ang barangay; at hindi ito salungat sa province/city na tama sa line ng model.
     * Ang note ay isang linya lang: galing sa form ang laman nito (hindi pinagkakatiwalaan).
     */
    public static function mapForm(array $form, string $confidence, array $maps, ?string $modelProv, ?string $modelCity): array
    {
        $c = trim((string) ($form['city'] ?? '')); $b = trim((string) ($form['brgy'] ?? '')); $p = trim((string) ($form['province'] ?? ''));
        if ($confidence === 'low' || $c === '' || $b === '') return [null, ''];
        foreach ([$c, $b, $p] as $v) if (mb_strlen($v, 'UTF-8') > self::FORM_PLACE_MAX) return [null, ''];

        $place = self::mapPlace($c, $p, $maps, $modelProv, $modelCity);
        if ($place['result'] !== 'one') return [null, $place['note']];
        $label = self::barangayOf($b, $place['province'], $place['city'], $maps, new MacroChecker());
        if ($label === null) return [null, $place['note'] . ' · barangay "' . self::oneLine($b) . '" wala o hindi iisa sa list ng ' . $place['city']];

        return [[$place['province'], $place['city'], $label], $place['note']];
    }

    /** Ang nag-iisang label ng barangay sa list ng city, o null kapag blangko, wala o hindi iisa. */
    private static function barangayOf(string $brgy, string $prov, string $city, array $maps, MacroChecker $mc): ?string
    {
        $labels = $maps['brgysByCityProv'][MacroChecker::normPlace($city) . '|' . MacroChecker::normProv($prov)] ?? [];

        return $labels ? $mc->matchBarangayInList($brgy, $labels) : null;
    }

    /**
     * Ang province at city ng form sa list: ang mga hakbang ng mapForm() bago ang barangay, na gamit din ng ownCheck().
     * result: `one` (iisa), `none` (blangko o walang tumugmang city) o `unclear` (higit sa isa, o may salungat). Walang
     * confidence dito: ang tumatawag ang nagpapasya kung gagamitin ang low.
     *
     * @return array{result: string, note: string, province?: string, city?: string}
     */
    private static function mapPlace(string $c, string $p, array $maps, ?string $modelProv, ?string $modelCity): array
    {
        if ($c === '') return ['result' => 'none', 'note' => ''];

        $mc  = new MacroChecker();
        $ask = fn (string $city): array => $mc->mapResolvedToList(['province' => $p, 'city' => $city, 'province_aliases' => [], 'confidence' => 'high'], $maps);
        $one = $ask($c);
        $note = self::oneLine((string) $one['note'], 1000);
        if ($one['city'] === null || $one['province'] === null) return ['result' => $one['city_ambiguous'] ? 'unclear' : 'none', 'note' => $note];
        $mapProv = (string) $one['province']; $mapCity = (string) $one['city'];

        // Mas pinipili ng mapper ang label na kapareho ng sulat kaysa sa label na may "city": tanungin ulit na may "City".
        // Walang sagot sa pangalawang tanong = walang ibang city na ganoon ang pangalan (hindi iyon tie).
        // Ganoon din pabalik: ang city na isinulat NA MAY "city" ay tinatanong ulit nang wala ito, dahil may tunay na city
        // na walang "city" sa label nito ("San Carlos City": Pangasinan o Negros Occidental?).
        $tie     = fn (string $other): array => ['result' => 'unclear', 'note' => self::oneLine('city "' . $c . '" ambiguous sa list: ' . $mapProv . '/' . $mapCity . ' | ' . $other . ' → tao', 1000)];
        $differs = fn (array $r): bool => $r['city_ambiguous'] || ($r['city'] !== null && ((string) $r['city'] !== $mapCity || (string) $r['province'] !== $mapProv));
        $bare    = trim(explode(',', $c)[0]);
        $bareKey = MacroChecker::normCityKey($bare);
        $withCity = str_ends_with($bareKey, ' city');
        $second  = $withCity ? trim(substr($bareKey, 0, -5)) : $bare . ' City';
        if ($second !== '') {
            $two = $ask($second);
            if ($differs($two)) {
                return $tie($two['city'] !== null ? $two['province'] . '/' . $two['city'] : 'higit sa isa kapag ' . ($withCity ? 'walang' : 'may') . ' "City"');
            }
        }

        // Ang province na isinulat sa form ay dapat ang province ng namapang city. Kapag iisa lang ang kandidato, hindi na
        // tinitingnan ng mapper ang province: "Samal" ng Davao del Norte ay nagiging SAMAL ng Bataan. Ang tanging lusot ay
        // ang tunay na filing ng list (Cotabato City ay nasa COTABATO kahit Maguindanao ang sabi ng tao).
        // Ang lusot ay para lang sa form na nagsabing CITY ito ("Cotabato City"), o na ang isinulat ay ang mismong pangalan
        // ng province ng list ("Cotabato" ng COTABATO): ang "Baguio" lang na may ibang province ay hindi hinuhulaan.
        $filing   = ($withCity || $bareKey === MacroChecker::normCityKey($mapProv)) && self::onlyCityOfItsName($mapProv, $mapCity, $maps);
        $saidProv = $p !== '' ? $mc->provinceLabelFromList($p, $maps) : null;
        if ($saidProv !== null && $saidProv !== $mapProv && !$filing) {
            return $tie('province ng form: ' . $saidProv);
        }
        // Ang mapper ay pumuputol sa unang kuwit ("Jaro, Iloilo City" → "Jaro" → bayan sa Leyte). Ang bawat natirang bahagi,
        // at ang province ng form na hindi province sa list, ay pangalan din ng lugar: kapag province ito, dapat iyon ang
        // province ng namapang city; kapag city ito, dapat iyon din ang namapang city. Ang bahaging hindi province at hindi
        // city sa list ("Ilo-ilo", "Western Visayas", "DDN") ay HINDI pagsang-ayon: hindi alam kung alin → tao.
        $others = array_slice(array_map('trim', explode(',', $c)), 1);
        if ($p !== '' && $saidProv === null) $others[] = $p;
        foreach ($others as $part) {
            if ($part === '') continue;
            $partProv = $mc->provinceLabelFromList($part, $maps);
            if ($partProv !== null) {
                if ($partProv !== $mapProv && !$filing) return $tie('province: ' . $partProv);
                continue;
            }
            // Ibang sulat ng isang province ng list ("Iloilo Province", "Ilo-ilo"): province pa rin iyon, at dapat tugma.
            $loose = self::looseProvince($part, $maps, $mc);
            if ($loose !== null && $loose !== $mapProv && !$filing) return $tie('province: ' . $loose);
            $isMappedCity = false;
            foreach ([$part, $part . ' City'] as $wording) {
                $r = $ask($wording);
                if ($differs($r)) return $tie($r['city'] !== null ? $r['province'] . '/' . $r['city'] : '"' . $part . '" higit sa isa');
                if ($r['city'] !== null) $isMappedCity = true;
            }
            if ($loose === null && !$isMappedCity) return $tie('"' . $part . '" hindi province at hindi city sa list');
        }
        if (($modelCity !== null && ($modelCity !== $mapCity || $modelProv !== $mapProv)) || ($modelCity === null && $modelProv !== null && $modelProv !== $mapProv)) {
            return ['result' => 'unclear', 'note' => $note . ' — iba sa line ng model (' . $modelProv . ($modelCity !== null ? '/' . $modelCity : '') . ') → tao'];
        }

        return ['result' => 'one', 'note' => $note, 'province' => $mapProv, 'city' => $mapCity];
    }

    /**
     * Ang province ng list na ibang sulat lang ang isinulat: tinanggal ang "province" / "prov" / "of" at ang panaklong sa
     * dulo, at inihambing nang walang espasyo at gitling ("Iloilo Province", "Ilo-ilo", "Iloilo (Region 6)" → ILOILO).
     * Null kapag wala, o kapag higit sa isang province ang tumugma.
     */
    private static function looseProvince(string $wording, array $maps, MacroChecker $mc): ?string
    {
        $s = preg_replace('/\([^)]*\)\s*$/u', ' ', $wording) ?? $wording;
        $s = preg_replace('/\b(province|prov|of)\b/u', ' ', MacroChecker::normPlace($s)) ?? '';
        $s = trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
        if ($s === '') return null;
        $label = $mc->provinceLabelFromList($s, $maps);
        if ($label !== null) return $label;
        $compact = str_replace(' ', '', $s);
        $hits = [];
        foreach (($maps['provincesSet'] ?? []) as $key => $provLabel) {
            if (str_replace(' ', '', (string) $key) === $compact) $hits[(string) $provLabel] = true;
        }

        return count($hits) === 1 ? (string) array_key_first($hits) : null;
    }

    /**
     * Ang label ba na ito ay isang CITY (may "city" sa label) at ang NAG-IISANG city o bayan sa buong list na ganoon ang
     * pangalan, sa anumang sulat (may province sa unahan ng label o wala, may "city" o wala)? Ito lang ang kasong
     * tinatanggap na iba ang province ng form sa province ng list: isang bayan na may kapangalan ay hindi hinuhulaan.
     */
    public static function onlyCityOfItsName(string $prov, string $city, array $maps): bool
    {
        $prefixes = ['north cotabato', 'south cotabato', 'metro manila', 'ncr'];
        foreach (($maps['provincesSet'] ?? []) as $label) $prefixes[] = MacroChecker::normCityKey((string) $label);
        $prefixes = array_values(array_unique(array_filter($prefixes)));
        usort($prefixes, fn ($a, $b) => strlen($b) <=> strlen($a));
        // Ang pangalan lang: walang province sa unahan, walang "city" sa dulo.
        $name = function (string $label) use ($prefixes): string {
            $key = MacroChecker::normCityKey($label);
            foreach ($prefixes as $pk) {
                $rest = str_starts_with($key, $pk . ' ') ? substr($key, strlen($pk) + 1) : '';
                if ($rest !== '' && $rest !== 'city') { $key = $rest; break; }
            }

            return str_ends_with($key, ' city') ? trim(substr($key, 0, -5)) : $key;
        };
        if (!str_ends_with(MacroChecker::normCityKey($city), ' city')) return false;
        $mine = $name($city);
        if ($mine === '') return false;
        $same = 0;
        foreach (($maps['citiesByProv'] ?? []) as $cities) {
            foreach ($cities as $label) {
                if ($name((string) $label) === $mine && ++$same > 1) return false;
            }
        }

        return $same === 1;
    }

    /**
     * Sinabi ba ng customer ang barangay na ito? Ang tatlong pinagmulan (chat, Pancake history na nakita ng model, mga
     * sariling block ng customer) ay pinagdudugtong ng line break, kaya walang hit na tumatawid mula sa isa papunta sa iba.
     * ['result' => phrase|compact|near|none, 'score' => int]
     *
     * Ang barangay na kapangalan ng sarili nitong city, bayan o province ay kumpirmado lang kapag may barangay word sa
     * tabi nito: ang ulit ng pangalan (address na dalawang beses isinulat, kopya ng chat sa history, "Quezon St") ay
     * pangalan pa rin ng bayan o province, hindi ng barangay.
     *
     * Hindi rin kumpirmado kapag may pinagmulang bumabanggit ng IBANG barangay ng parehong city.
     */
    public static function confirmedByText(string $brgy, string $city, string $prov, string $formBrgy, array $sources, array $maps): array
    {
        $labels = $maps['brgysByCityProv'][MacroChecker::normPlace($city) . '|' . MacroChecker::normProv($prov)] ?? [];
        $found  = AstraBarangayMatcher::confirmWithWording(implode("\n", $sources), $brgy, $formBrgy, $labels);
        if ($found['result'] === 'none') return $found;
        $none = ['result' => 'none', 'score' => 0];
        // Dalawang magkaibang barangay ng city sa text ng customer, sa alinmang pinagmulan: hindi malinaw kung alin.
        $places = self::placeNames($city, $prov);
        foreach ($sources as $source) {
            if (AstraBarangayMatcher::namesAnother((string) $source, $brgy, $labels, $places)) return $none;
        }
        if (!self::namedLikeItsCity($brgy, $city, $prov)) return $found;
        foreach ($sources as $source) {
            if (AstraBarangayMatcher::confirmWithWording((string) $source, $brgy, $formBrgy, $labels, true)['result'] !== 'none') return $found;
        }

        return $none;
    }

    /** Mga pangalan (key) ng city o bayan — may province sa unahan ng label o wala — at ng province ng line. */
    private static function placeNames(string $city, string $prov): array
    {
        $name  = MacroChecker::normCityKey($city);
        $names = [$name, MacroChecker::normBrgyKey(str_replace('-', ' ', $prov))];
        foreach ([MacroChecker::normCityKey($prov), 'north cotabato', 'south cotabato', 'metro manila', 'ncr'] as $prefix) {
            if ($prefix !== '' && str_starts_with($name, $prefix . ' ')) $names[] = substr($name, strlen($prefix) + 1);
        }

        return $names;
    }

    /**
     * Kapangalan ba ng barangay ang sarili nitong city o bayan (may province sa unahan ng label o wala, may "city" o wala),
     * o ang province nito o magkakasunod na salita ng pangalan ng province ("Pitogo, Quezon", "Motiong, Western Samar")?
     * Ang customer na bayan at province lang ang ibinigay ay wala pang sinasabing barangay.
     */
    public static function namedLikeItsCity(string $brgy, string $city, string $prov): bool
    {
        $key = MacroChecker::normBrgyKey(preg_replace('/\([^)]*\)/u', ' ', $brgy) ?? $brgy);
        if ($key === '') return false;
        $name  = MacroChecker::normCityKey($city);
        $names = [$name];
        foreach ([MacroChecker::normCityKey($prov), 'north cotabato', 'south cotabato', 'metro manila', 'ncr'] as $prefix) {
            if ($prefix !== '' && str_starts_with($name, $prefix . ' ')) $names[] = substr($name, strlen($prefix) + 1);
        }
        foreach ($names as $n) {
            // Pati ang magkakasunod na salita ng pangalan ng bayan: ang "Santa Marcela, Apayao" ay hindi pa barangay na MARCELA.
            if (str_contains(' ' . $n . ' ', ' ' . $key . ' ')) return true;
        }

        return str_contains(' ' . MacroChecker::normBrgyKey(str_replace('-', ' ', $prov)) . ' ', ' ' . $key . ' ');
    }

    /** Isang linya: ang line break at sunod-sunod na whitespace ay isang espasyo, saka pinuputol sa $max character. */
    public static function oneLine(string $s, int $max = self::BLOCK_VALUE_MAX): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', $s) ?? ''), 0, $max);
    }

    /**
     * Patunayan na nasa list ang J&T labels na pinili ng AI; ibalik ang EKSAKTONG label mula sa list.
     * [province, city, barangay, note, mga linya ng evidence (kapag ang list ang nagtama ng province)]
     */
    public static function validateJnt(array $jnt, array $maps): array
    {
        $p = trim((string) ($jnt['province'] ?? '')); $c = trim((string) ($jnt['city'] ?? '')); $b = trim((string) ($jnt['barangay'] ?? ''));
        if ($p === '' && $c === '' && $b === '') return [null, null, null, 'walang J&T label (hindi matukoy ni Astra → tao)', []];

        $pk = MacroChecker::normProv($p);
        $provLabel = $maps['provincesSet'][$pk] ?? null;

        $cityLabel = null;
        if ($provLabel !== null) {
            foreach (($maps['citiesByProv'][$pk] ?? []) as $cl) {
                if (MacroChecker::normPlace((string) $cl) === MacroChecker::normPlace($c)) { $cityLabel = (string) $cl; break; }
            }
        }
        // Ang LIST ang masusunod sa province: kung wala/mali ang province pero IISA ang city na ito sa buong list
        // (hal. COTABATO-CITY ay nasa COTABATO kahit "Maguindanao del Norte" ang sabi ng PSA/AI), kunin ang province mula sa list.
        $note = '';
        $lines = [];
        if ($cityLabel === null && $c !== '') {
            $hits = $maps['provincesByCity'][MacroChecker::normPlace($c)] ?? [];
            if (count($hits) === 1) {
                $fixedProv = (string) $hits[0];
                $fpk = MacroChecker::normProv($fixedProv);
                foreach (($maps['citiesByProv'][$fpk] ?? []) as $cl) {
                    if (MacroChecker::normPlace((string) $cl) === MacroChecker::normPlace($c)) { $cityLabel = (string) $cl; break; }
                }
                if ($cityLabel !== null) {
                    $note = 'province ' . ($p !== '' ? '"' . $p . '"' : '(wala)') . ' → ' . $fixedProv . ' (filing ng list para sa ' . $cityLabel . ')';
                    $provLabel = $maps['provincesSet'][$fpk] ?? $fixedProv;
                    $pk = $fpk;
                    $lines[] = 'LIST: ' . $note;
                }
            }
        }
        if ($provLabel === null) return [null, null, null, 'province "' . $p . '" wala sa list', $lines];
        if ($cityLabel === null) return [$provLabel, null, null, 'city "' . $c . '" wala sa list ng ' . $provLabel, $lines];

        $brgyLabel = null;
        $target = MacroChecker::normPlace(preg_replace('/\b(barangay|brgy\.?)\b/iu', ' ', $b) ?? $b);
        foreach (($maps['brgysByCityProv'][MacroChecker::normPlace($cityLabel) . '|' . $pk] ?? []) as $bl) {
            $clean = preg_replace('/\b(barangay|brgy\.?)\b/iu', ' ', (string) $bl) ?? (string) $bl;
            if (MacroChecker::normPlace($clean) === $target) { $brgyLabel = (string) $bl; break; }
        }
        if ($brgyLabel === null) return [$provLabel, $cityLabel, null, 'barangay "' . $b . '" wala sa list ng ' . $cityLabel, $lines];

        return [$provLabel, $cityLabel, $brgyLabel, '', $lines];
    }

    /** Nabanggit ba sa text ang isang barangay label? (Roman↔digits, tanggal "barangay", "(POB.)"; compact match para sa "nabag o"↔NABAGO) */
    public static function mentions(string $hay, string $label): bool
    {
        $needle = MacroChecker::normBrgyKey(preg_replace('/\([^)]*\)/u', ' ', $label) ?? $label);
        if ($needle === '' || strlen($needle) < 2) return false;
        $h = ' ' . MacroChecker::normBrgyKey($hay) . ' ';
        if (str_contains($h, ' ' . $needle . ' ')) return true;
        $hc = str_replace(' ', '', $h); $nc = str_replace(' ', '', $needle);
        return strlen($nc) >= 5 && str_contains($hc, $nc);
    }

    /** Ang mga block ng CUSTOMER lang (tinanggal ang mga ASTRA block), huling 2 block. */
    public static function customerBlocks(string $cxd): string
    {
        $cxd = str_replace("\r\n", "\n", trim($cxd));
        if ($cxd === '') return '';
        $cxd = preg_replace('/' . preg_quote(AstraEncoder::BLOCK_MARK, '/') . '.*?\n---(\n|$)/su', '', $cxd) ?? $cxd;
        $cxd = trim($cxd);
        if ($cxd === '') return '';
        // huling 2 block (---…---)
        preg_match_all('/---\s*\n(.*?)\n---/su', $cxd, $m);
        $blocks = $m[1] ?? [];
        if (!$blocks) return mb_substr($cxd, -1500);
        return implode("\n---\n", array_slice($blocks, -2));
    }

    /** Pinakabago ang mahalaga sa Pancake history: kung mahaba, ang HULING 7000 chars ang isasama, may markang "cut". */
    public static function cutHistory(string $chat): string
    {
        $max = self::HISTORY_MAX;
        if ($chat !== '' && mb_strlen($chat, 'UTF-8') > $max) {
            $chat = "[…cut: earlier part omitted, latest messages follow]\n" . mb_substr($chat, -$max, null, 'UTF-8');
        }
        return $chat;
    }

    public static function cleanName(string $n): string
    {
        $n = trim(preg_replace('/\s+/u', ' ', $n) ?? $n);
        $n = str_replace(['Ã±', 'Ã‘'], ['ñ', 'Ñ'], $n);
        return mb_substr($n, 0, 120);
    }

    public static function normalizePhone(string $raw): ?string
    {
        $d = preg_replace('/\D+/', '', $raw) ?? '';
        if ($d === '') return null;
        if (str_starts_with($d, '63') && strlen($d) >= 12) $d = substr($d, 2);
        $d = ltrim($d, '0');
        return $d === '' ? null : $d;
    }

    /** Ang address ng form: ang iisang panuntunan ng landmark (AddressLandmark), pareho sa encode order. */
    public static function composeAddress(array $form): string
    {
        return self::composeAddressResult($form)['address'];
    }

    /**
     * Ang composeAddress na may talaan (spec 313): result = added / kept / none / no_room, dropped = ang bahaging tinanggal.
     * @return array{address: string, result: string, dropped: array<int, string>}
     */
    public static function composeAddressResult(array $form): array
    {
        return AddressLandmark::composeResult([$form['house_number'] ?? '', $form['purok_sitio'] ?? '', $form['address'] ?? ''], (string) ($form['landmark'] ?? ''));
    }
}
