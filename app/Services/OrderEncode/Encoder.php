<?php

namespace App\Services\OrderEncode;

use App\Services\AddressLandmark;
use App\Services\AddressLine;
use App\Services\AddressLineCode;
use Throwable;

/**
 * Isang order mula umpisa hanggang dulo, sa ayos ng dalawang script: auto-encode.gs (ENCODER: hakbang 2 hanggang 7) at saka
 * ang 1.0 OUTPUT (Checker) sa row ng DATABASE. Walang sinusulat sa labas: ibinabalik lang ang resulta.
 */
final class Encoder
{
    /** Ang ADDRESS na iniwan ng staff (spec 322): ito ang line, walang tawag sa malakas na model. */
    private ?string $keptLine = null;

    /**
     * $writer at $lineMode (spec 322): ang malakas na model ng Address Line 1. off = gaya ng dati; shadow = tumatakbo rin ito at
     * ang sagot ay nasa outputs.line_shadow lang; live = ito ang sumusulat ng ADDRESS at ang address line ay code ng checker.
     */
    public function __construct(private Macro $macro, private Locations $loc, private Gpt $gpt, private Steps $steps, private ?Rules $rules = null,
        private ?AddressLineWriter $writer = null, private string $lineMode = 'off')
    {
    }

    /** Ang ADDRESS ng row na inayos ng staff (edited_address o linya ng tao sa HISTORICAL LOGS); null = wala. */
    public function keepLine(?string $line): static
    {
        $this->keptLine = $line;

        return $this;
    }

    /**
     * @return array{outputs: array<string, mixed>, db: array<string, string>, error: ?string}
     */
    public function run(Input $in): array
    {
        $date = $in->get('date');
        $page = $in->get('page');
        $name = $in->get('name');
        $phone = $in->get('phone');
        $input = $in->get('input');
        $shop = $in->get('shop');
        $cxd = $in->get('cxd');

        // STEP 2: extractAddressPartsRow2
        $parts = Parse::addressParts($cxd);
        $cell = ['J' => $parts['name'], 'K' => $parts['phone'], 'L' => '', 'M' => $parts['province'], 'N' => $parts['city'], 'O' => $parts['barangay']];
        $this->steps->add('parse_parts', 'OK', ['name' => $parts['name'] !== '', 'phone' => $parts['phone'] !== '', 'province' => $parts['province'],
            'city' => $parts['city'], 'barangay' => $parts['barangay']]);
        // Ang mga bahagi ng address ng form (spec 311): ang ADDRESS mula sa code kapag may tunay na bahagi; '' = ang AI, gaya ng dati.
        $form = FormAddress::read($cxd);
        $explained = FormAddress::composeExplained($form);
        $fromForm = $form['shape'] === 'parts' ? $explained['address'] : '';
        // Spec 313: ang anyo, ang mga linyang nabasa at ang bahaging tinanggal (at bakit) ay nasa step, walang text ng customer.
        // Ang dropped at trimmed ay sa anyong parts lang: sa one_line at none ay ang AI ang gumagawa ng line.
        $addrInfo = array_filter(['shape' => $form['shape'], 'read' => $explained['read']]
            + ($form['shape'] === 'parts' ? ['dropped' => $explained['dropped'], 'trimmed' => $explained['trimmed']] : []), fn ($v) => $v !== []);

        // Spec 322 live: ang malakas na model ang sumusulat ng address line, kaya walang tawag ng mahinang model para rito at walang
        // binubuo mula sa form; ang lalawigan, lungsod, barangay, pangalan at phone ay gaya ng dati.
        $strong = $this->lineMode === 'live' && $this->writer !== null;
        $error = null;
        try {
            // STEP 3: extractAddressLine1WithLandmark
            $raw = Text::jsTrim($cxd);
            if ($strong) {
                $this->steps->add('address_line1', 'SKIP:STRONG_MODEL', $addrInfo);
            } elseif ($fromForm !== '') {
                // Spec 311: ang form ay may House Number / Purok/Sitio, kaya binubuo sa code gaya ng Astra; ang AI ay tinatanggal ang purok.
                $cell['L'] = $fromForm;
                $this->steps->add('address_line1', 'FORM_PARTS', $addrInfo);
            } elseif ($raw === '' || !$this->gpt->hasKey()) {
                $this->steps->add('address_line1', 'SKIP:' . ($raw === '' ? 'H_EMPTY' : 'NO_KEY'), $addrInfo);
            } else {
                // Spec 313: pinangalanan ang mga bahaging dapat manatili (gaya ng name_addr ng checker); ang purok ay idinudugtong pa
                // rin sa code pagkatapos, anuman ang isagot ng model.
                $prompt = "Extract Address Line 1 including landmark. Keep every address part the customer gave, as written: purok/sitio/zone, house/lot/block number, street, subdivision/village, building and landmark. Remove name, phone number, barangay, city, province, zip code, and instructions. Do not explain. Return only the address line. If there is no address line (for example the Address field is blank), return an empty string, never a field label such as \"Address:\".\n\nInput:\n" . $raw;
                try {
                    $cell['L'] = $this->gpt->extract('You are a helpful assistant that extracts Address Line 1 including the landmark only.', $prompt);
                    // Ang hindi tunay na address line ("n/a", "Address:", ".", ang lugar lang kapag "fix" ang setting; spec 311 at 312) ay blangko, para
                    // subukan pa ng fill_missing at ng checker.
                    if ($cell['L'] !== '' && !AddressLine::isReal($cell['L'], $cell['O'], $cell['N'], $cell['M'])) {
                        $this->steps->add('address_line1', 'PLACEHOLDER', $this->gpt->meta() + $addrInfo + ['raw' => $cell['L']]);
                        $cell['L'] = '';
                    } else {
                        $this->steps->add('address_line1', $cell['L'] !== '' ? 'WROTE_ADDRESS_LINE1' : 'EMPTY_RESPONSE', $this->gpt->meta() + $addrInfo + $this->rawIfEmpty($cell['L']));
                    }
                } catch (Throwable $e) {
                    $this->steps->add('address_line1', 'ERR_ADDRESS_LINE1:' . $e->getMessage(), $this->gpt->meta() + $addrInfo);
                }
            }

            // STEP 4: extractDetails
            $ip = Parse::itemPrice($shop);
            $cell['U'] = $ip['item'];
            $cell['V'] = $ip['price'];
            $this->steps->add('item_price', 'OK', ['item' => $ip['item'], 'price' => $ip['price']]);

            // STEP 5: checkMissingFieldsAndAutoFill
            $this->fillMissing($cell, Text::jsTrim($name) . ' ' . Text::jsTrim($phone) . ' ' . Text::jsTrim($input), $strong);

            // STEP 6: Macro
            $this->rules?->begin($parts);
            $m = $this->macro->run($cell['M'], $cell['N'], $cell['O'], null); // R3 (unahin ang isinulat sa unang candidate) ay tinanggal: nalilito kapag napagpalit ang mga field
            $this->steps->add('macro', $m === null ? 'SKIP:NO_PLACE' : 'OK', $m === null ? [] : [
                'p1' => $m['p1'], 'points' => $m['points'], 'candidates' => $m['candidates'], 'remark' => $m['remark'], 'icon' => $m['icon']]);
            $m ??= ['remark' => '', 'icon' => '', 'province' => '', 'city' => '', 'barangay' => ''];

            // Natutunang address: kapag may approved na note ang eksaktong isinulat, ang lugar ay galing doon at walang remark.
            if (($note = $this->rules?->lookupNote()) !== null) {
                $m = ['remark' => '', 'icon' => '✅', 'province' => $note->province, 'city' => $note->city, 'barangay' => $note->barangay] + $m;
                $this->steps->add('note_hit', 'NOTE_HIT', ['note' => $note->id, 'key' => $note->written_key, 'province' => $note->province, 'city' => $note->city, 'barangay' => $note->barangay]);
            }
        } catch (Throwable $e) {
            $error = $this->steps->redact($e->getMessage());
            $m = ['remark' => '', 'icon' => '', 'province' => '', 'city' => '', 'barangay' => ''];
        }

        // STEP 7: storeAndTransferEncoderValues (A..N ng DATABASE)
        $db = array_fill_keys(range('A', 'W'), '');
        $write = [
            'A' => $date, 'B' => $cell['J'], 'C' => $cell['K'], 'D' => $cell['L'], 'E' => $m['province'], 'F' => $m['city'], 'G' => $m['barangay'],
            'H' => $cell['U'] ?? '', 'I' => $cell['V'] ?? '', 'J' => $page,
            'K' => self::allUserInput($in), 'L' => $shop, 'M' => $cxd, 'N' => $m['remark'],
        ];
        foreach ($write as $col => $v) $db[$col] = Text::sheetValue($v);

        // 1.0 OUTPUT
        $checker = new Checker($db, $this->loc, $this->gpt, $this->steps, $this->rules, $strong);
        try {
            $checker->run();
        } catch (Throwable $e) {
            $error ??= $this->steps->redact($e->getMessage());
        }
        $db = $checker->cells;
        // Walang placeholder sa ADDRESS kailanman: hinaharangan nito ang checker at umaabot ito sa J&T label (spec 311). Pati
        // ang label, filler, bantas, piraso, o lugar lang kapag "fix" ang setting (spec 312): hindi tunay na address line, kaya blangko.
        if (Text::jsTrim($db['D']) !== '' && !AddressLine::isReal($db['D'], $db['G'], $db['F'], $db['E'])) {
            $this->steps->add('address_placeholder', 'CLEARED', ['raw' => $db['D']]);
            $db['D'] = '';
        }
        // Ang line ng malakas na model ay ang sinubukang line (spec 322): walang purok o landmark na idinudugtong sa code.
        if (!$strong) {
            $composed = $fromForm !== '' && Text::jsTrim($db['D']) === Text::sheetValue($fromForm);
            // Ang purok/sitio/zone ng customer na wala sa address line ay idinudugtong sa code (spec 311 at 313), anuman ang anyo.
            $this->purok($db, $form, $cxd, $input, $composed);
            // Ang landmark ng form ay idinudugtong sa address line ng AI ayon sa panuntunan (hindi iniaasa sa prompt). Pagkatapos ng
            // checker, para ang lugar na sinuri nito ay ang dati pa rin.
            $this->landmark($db, $cxd, $input, $form, $composed);
        }

        $w = Text::jsTrim($db['W']);
        $s = Text::jsTrim($db['S']);
        $final = $w !== '' ? $w : $s;

        $outputs = [
            'name' => $db['B'], 'phone' => $cell['K'] ?? '', 'address_line' => $db['D'], 'province' => $db['E'], 'city' => $db['F'], 'barangay' => $db['G'],
            'item' => $db['H'], 'cod' => $db['I'], 'remark' => $db['N'], 'icon' => $m['icon'],
            'r' => $db['R'], 's' => $db['S'], 't' => $db['T'], 'u' => $db['U'], 'v' => $db['V'], 'w' => $db['W'],
            'final' => $final, 'proceed' => $final === '✅', 'candidates' => $m['candidates'] ?? null, 'phone_ok' => $checker->phoneOk,
        ];
        if ($this->rules) {
            // R6: ang mas buong label ng parehong barangay, o hold kapag may ibang barangay/city na nabanggit sa chat (hindi sa note hit).
            $hold = null;
            if ($outputs['proceed'] && !$this->rules->noteHit) {
                $amb = $this->rules->ambiguity($db['E'], $db['F'], $db['G'], Text::jsTrim($input) !== '' ? $input : $cxd);
                if (isset($amb['barangay'])) {
                    $this->steps->add('rule_label', 'R6_LONGER_LABEL', ['old' => $db['G'], 'new' => $amb['barangay']]);
                    $db['G'] = $outputs['barangay'] = $amb['barangay'];
                }
                if (isset($amb['hold'])) $hold = ['rule' => 'R6', 'reason' => $amb['hold']];
            }
            // R2 at R4: ang ✅ ay hold kapag iba ang province sa isinulat o ang kombinasyon ay wala sa J&T file.
            if (!$hold) $hold = $outputs['proceed'] ? $this->rules->checkFinal($db['E'], $db['F'], $db['G']) : null;
            if ($final === 'Province' && !$this->rules->noteHit && ($why = $this->rules->provinceContradiction($db['E'])) !== null) $hold = ['rule' => 'R2', 'reason' => $why]; // ang checker ay hindi ginawang ✅
            if ($hold) {
                $outputs['proceed'] = false;
                $this->steps->add('rule_hold', 'HOLD:' . $hold['rule'], ['rule' => $hold['rule'], 'reason' => $hold['reason']]);
            }
            $outputs += ['rules' => Rules::NAME, 'hold' => $hold, 'note_hit' => $this->rules->noteHit];
        }
        // Spec 322: ang Address Line 1 ng malakas na model, pagkatapos ng lugar (ang "PLACE ALREADY SET" ng prompt ay ang final na lugar).
        $line = $this->lineMode !== 'off' && $this->writer !== null ? $this->strongLine($db, $in) : null;
        if ($strong) {
            // Walang fallback: ang hindi tinanggap na line ay blangkong ADDRESS, at ang code ang nagsasabi sa bot kung ano ang itatanong.
            $db['D'] = $outputs['address_line'] = $line['accepted'] ? Text::sheetValue($line['line']) : '';
        }
        // R7 (spec 312): walang PROCEED kapag walang tunay na address line, kahit ✅ ang lugar: walang kalye, purok o landmark
        // ang J&T. Sa sheet mode din. Ang hold ay "TO FIX" na may dahilan sa LiveOrder.
        if ($outputs['proceed'] && !AddressLine::isReal($db['D'], $db['G'], $db['F'], $db['E'])) {
            $outputs['proceed'] = false;
            $outputs['hold'] = ['rule' => Rules::NO_ADDRESS, 'reason' => AddressLandmark::NO_ADDRESS_LINE];
            $this->steps->add('rule_hold', 'HOLD:' . Rules::NO_ADDRESS, $outputs['hold']);
        }
        if ($strong) {
            // Ang code ng checker ay ang salita ng lugar + "Address Line" (spec 322); ang dahilan ng hold ay nananatili sa AI ANALYZE.
            $outputs['line_missing'] = !$line['accepted'];
            if ($outputs['line_missing']) $outputs['final'] = AddressLineCode::with(AddressLineCode::forHold($outputs['hold']['rule'] ?? null, $final), true);
        } elseif ($line !== null) {
            // Shadow: ang sagot at ang code na sana ay isinulat, sa order_encodes lang; ang macro_output ay gaya ng dati.
            $rule = $outputs['hold']['rule'] ?? null;
            $wouldBe = $line['accepted'] ? ($rule !== null && $rule !== Rules::NO_ADDRESS ? 'TO FIX' : $final) : AddressLineCode::with(AddressLineCode::forHold($rule, $final), true);
            $outputs['line_shadow'] = ['line' => $line['line'], 'complete' => $line['complete'], 'accepted' => $line['accepted'], 'code' => $wouldBe,
                'missing' => $line['missing'], 'ok' => $line['ok']];
        }

        return ['outputs' => $outputs, 'db' => $db, 'error' => $error];
    }

    /**
     * Ang Address Line 1 ng malakas na model para sa order (spec 322): ang ADDRESS ng staff kapag mayroon (walang tawag), kung
     * hindi ang writer, na may isang step na "address_line_model" (WROTE, NOT_COMPLETE, FAILED o KEPT_STAFF).
     * @return array{ok: bool, accepted: bool, line: string, complete: bool, missing: string}
     */
    private function strongLine(array $db, Input $in): array
    {
        $mode = ['mode' => $this->lineMode];
        if ($this->keptLine !== null) {
            $kept = Text::jsTrim($this->keptLine);
            $real = AddressLine::isReal($kept, $db['G'], $db['F'], $db['E']);
            $this->steps->add('address_line_model', 'KEPT_STAFF', $mode + ['real' => $real]);

            return ['ok' => true, 'accepted' => $real, 'line' => $kept, 'complete' => $real, 'missing' => ''];
        }
        $r = $this->writer->write($db['K'], $in->get('cxd'), $db['E'], $db['F'], $db['G'], [$db['C'], $in->get('phone')]);
        $status = !$r['ok'] ? 'FAILED' : ($r['accepted'] ? 'WROTE' : 'NOT_COMPLETE');
        $meta = $r['requests'] > 0 ? ['model' => $r['model'], 'requests' => $r['requests'], 'tokens_in' => $r['tokens_in'], 'tokens_out' => $r['tokens_out'], 'ms' => $r['ms'], 'cost' => $r['cost']] : [];
        $this->steps->add('address_line_model', $status, $meta + $mode + ['line' => $r['line'], 'complete' => $r['complete'], 'missing' => $r['missing'],
            'phone_stripped' => $r['phone_stripped']] + ($r['error'] !== null ? ['error' => $r['error']] : []) + ($r['raw'] !== $r['line'] ? ['raw' => $r['raw']] : []));

        return $r;
    }

    /** Ang K ng DATABASE (VALL_USER_INPUT ng storeAndTransferEncoderValues): ang buong usapan na binabasa ng GPT. */
    public static function allUserInput(Input $in): string
    {
        return 'FB NAME: ' . $in->get('name') . "
PHONE NUMBER: " . $in->get('phone') . "
" . $in->get('input') . "
" . $in->get('shop');
    }

    /** checkMissingFieldsAndAutoFill: ang blangkong J..O ay itinatanong sa GPT, isa-isa, at isinusulat kahit blangko ang sagot. */
    private function fillMissing(array &$cell, string $conversation, bool $strong = false): void
    {
        // Ang script ay tinitingnan kung walang laman ang pinagsamang text; ang tatlong blangko ay "  " pa rin, kaya hindi ito nilalaktawan.
        if ($conversation === '' || !$this->gpt->hasKey()) {
            $this->steps->add('fill_missing', 'SKIP:' . ($conversation === '' ? 'NO_CONVERSATION' : 'NO_KEY'));

            return;
        }
        $labels = ['J' => 'Name', 'K' => 'Phone Number', 'L' => 'Address Line 1', 'M' => 'Province', 'N' => 'City', 'O' => 'Barangay'];
        // Spec 322 live: ang address line ay sa malakas na model lang.
        if ($strong) unset($labels['L']);
        $missing = array_keys(array_filter($labels, fn ($l, $c) => Text::jsTrim($cell[$c]) === '', ARRAY_FILTER_USE_BOTH));
        if (!$missing) {
            $this->steps->add('fill_missing', 'ALL_FILLED');

            return;
        }
        foreach ($missing as $c) {
            $label = $labels[$c];
            $prompt = "\"{$conversation}\"\n\nExtract only the {$label}. Answer with the exact {$label} only. No explanation.";
            // Spec 313: ang address line ay buo, kasama ang purok (gaya ng STEP 3).
            if ($c === 'L') $prompt .= ' Keep every address part the customer gave: purok/sitio/zone, house/lot/block number, street, subdivision/village, building and landmark.';
            try {
                $out = $this->gpt->extract('You are a helpful assistant that extracts missing shipping details only.', $prompt);
                // Ang hindi tunay na address line ay blangko (spec 311 at 312), para ang checker ang kumuha nito sa usapan.
                $placeholder = $c === 'L' && $out !== '' && !AddressLine::isReal($out, $cell['O'], $cell['N'], $cell['M']);
                $cell[$c] = $placeholder ? '' : $out;
                $this->steps->add('fill_' . strtolower(str_replace(' ', '_', $label)), $placeholder ? 'PLACEHOLDER' : ($out !== '' ? 'WROTE_' . strtoupper(str_replace(' ', '_', $label)) : 'EMPTY_RESPONSE'),
                    $this->gpt->meta() + ['raw' => $out !== '' ? $out : ($this->gpt->last['raw'] ?? '')]);
            } catch (Throwable $e) {
                $this->steps->add('fill_' . strtolower(str_replace(' ', '_', $label)), 'ERR:' . $e->getMessage(), $this->gpt->meta());
            }
        }
    }

    /**
     * Ang landmark sa address line (D): landmark_added, landmark_kept (nasa address na), landmark_no_room (halos nasa limit na
     * ang address line: buo ito at walang landmark), no_landmark (wala o placeholder), o no_address (walang address line:
     * hindi ginagawang landmark lang ang address). Ang landmark ay ang "Landmark:" ng extracted details (source form), o,
     * kapag wala o placeholder iyon, ang iisang landmark na sinabi ng customer sa chat (source chat, spec 313). $composed:
     * ang address ay binuo mula sa mga bahagi ng form, kaya ang landmark ay idinadagdag gaya ng Astra (compose ng mga bahagi
     * at ng landmark, kasama ang no_room nito).
     */
    private function landmark(array &$db, string $cxd, string $chat, array $form, bool $composed): void
    {
        $landmark = Parse::landmark($cxd);
        $source = 'form';
        if (AddressLandmark::clean($landmark) === '') {
            $c = FormAddress::chatLandmark($form, $chat, [$db['G'], $db['F'], $db['E']]);
            if ($c['landmark'] === '') {
                $this->steps->add('landmark', 'no_landmark', $c['dropped'] !== null ? ['chat' => $c['dropped']] : []);

                return;
            }
            [$landmark, $source] = [$c['landmark'], 'chat'];
        }
        $address = Text::jsTrim($db['D']);
        // Ang placeholder ("unknown", "n/a"…) ay walang address line, gaya ng finalize ng checker.
        if (AddressLandmark::isPlaceholderAddress($address)) {
            $this->steps->add('landmark', 'no_address', ['landmark' => $landmark, 'source' => $source]);

            return;
        }
        $r = $composed ? FormAddress::composeExplained($form, $landmark) : AddressLandmark::apply($address, $landmark);
        if ($r['result'] === 'added') $db['D'] = Text::sheetValue($r['address']);
        $this->steps->add('landmark', 'landmark_' . $r['result'], ['landmark' => $landmark, 'source' => $source]);
    }

    /**
     * Ang purok/sitio/zone ng customer sa address line (D), spec 311 at 313: purok_added, purok_kept (nasa line na),
     * purok_none (walang address line, o may nakita pero hindi kinuha: dropped). source: form_purok (ang Purok/Sitio ng
     * form), details (ang ibang linya ng extracted details), chat (ang mga mensahe ng customer). Sa address na binuo mula
     * sa form, ang nakitang purok ay nagiging Purok/Sitio ng form at binubuo ulit ang line (kaya ang landmark ay gaya ng
     * dati). Walang step kapag walang purok kahit saan, kaya ang ibang order ay gaya ng dati.
     */
    private function purok(array &$db, array &$form, string $cxd, string $chat, bool $composed): void
    {
        $found = FormAddress::findPurok($form, $cxd, $chat, [$db['G'], $db['F'], $db['E']]);
        $extra = ['source' => $found['source']] + ($found['dropped'] !== [] ? ['dropped' => $found['dropped']] : []);
        if ($found['purok'] === []) {
            if ($found['dropped'] !== []) $this->steps->add('purok', 'purok_none', $extra);

            return;
        }
        // Ang Purok/Sitio ng form ay nasa binuong address na (o nasa ibang bahagi nito).
        if ($composed && $found['source'] === 'form_purok') return;
        $line = Text::jsTrim($db['D']);
        // Ang label lang ("Sitio:") ay hindi purok kailanman (spec 313, ayos pagkatapos ng release).
        $real = array_values(array_filter($found['purok'], fn ($p) => FormAddress::isPurokValue($p)));
        $missing = array_values(array_filter($real, fn ($p) => !FormAddress::hasPurok($line, $p)));
        if ($line === '' || $real === [] || $missing === []) {
            $this->steps->add('purok', 'purok_' . ($line === '' || $real === [] ? 'none' : 'kept'), $extra);

            return;
        }
        if ($composed) {
            $with = $form;
            $with['purok_sitio'] = implode(', ', $missing);
            $new = FormAddress::compose($with);
        } else {
            $new = $line;
            foreach ($missing as $p) $new = FormAddress::keepPurok($new, $p)['address'];
        }
        // purok_added lang kapag nasa bagong line talaga ang purok.
        if (array_filter($missing, fn ($p) => FormAddress::hasPurok($new, $p)) === []) {
            $this->steps->add('purok', 'purok_none', $extra);

            return;
        }
        if ($composed) $form = $with;
        $db['D'] = Text::sheetValue($new);
        $this->steps->add('purok', 'purok_added', $extra);
    }

    /** @return array<string, string> ang sagot ng OpenAI kapag walang nakuhang text (para makita kung bakit). */
    private function rawIfEmpty(string $text): array
    {
        return $text === '' ? ['raw' => (string) ($this->gpt->last['raw'] ?? '')] : [];
    }
}
