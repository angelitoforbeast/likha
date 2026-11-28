<?php

namespace App\Services\OrderEncode;

use App\Models\MacroOutput;
use App\Models\OrderEncode;

/**
 * Ang mga order_* variable ng flow: ang pinakabagong order row ng customer sa page na ito (PAGE + PSID, sa huling 7 araw;
 * ang pinakabago ng huling 24 oras ay iyon din kapag mayroon) at ang huling encode nito. Binabasa tuwing kailangan ng
 * takbo, kaya ang sequence step pagkatapos ng delay ay nakikita ang resulta ng encode na tumakbo sa background.
 */
class OrderVars
{
    public const NAMES = ['order_row_id', 'order_status', 'order_checker', 'order_hold_reason', 'order_missing', 'order_province', 'order_city', 'order_barangay',
        'order_address', 'order_name', 'order_phone', 'order_encode_state'];
    public const DAYS = 7;
    /** Mas mahaba sa timeout ng encode (600 s) at ni Astra (540 s), kasama ang pila ng express lane. */
    public const STALE_MINUTES = 30;
    /** Ang mga hold ng panuntunan na tungkol sa address (gaya ng FlowEncode::holdReason). */
    private const ADDRESS_RULES = ['R2', 'R4', 'R6', Rules::NO_ADDRESS];

    /** @return array<string, string> lahat ng NAMES; blangko (at state "none") kapag walang row */
    public static function read(string $page, string $psid): array
    {
        $out = array_fill_keys(self::NAMES, '');
        $out['order_encode_state'] = 'none';
        if (trim($page) === '' || trim($psid) === '' || $psid === '0') return $out;

        $row = MacroOutput::query()->where('PAGE', $page)->where('botcake_psid', $psid)
            ->where('ts_date', '>=', now('Asia/Manila')->subDays(self::DAYS)->toDateString())->orderByDesc('id')->first();
        if (!$row) return $out;

        $values = [];
        foreach (['PROVINCE', 'CITY', 'BARANGAY', 'ADDRESS', 'FULL NAME', 'PHONE NUMBER'] as $c) $values[$c] = (string) $row->{$c};
        $latest = OrderEncode::where('macro_output_id', $row->id)->where('mode', 'live')->orderByDesc('id')->first();
        $basis = self::basis($row);
        $reason = $basis ? FlowEncode::holdReason($basis['outputs'], $values, $basis['astra']) : '';

        return [
            'order_row_id' => (string) $row->id, 'order_status' => trim((string) $row->STATUS), 'order_checker' => trim((string) $row->{'APP SCRIPT CHECKER'}),
            'order_hold_reason' => $reason,
            // Ang eksaktong kulang sa address (spec 315), mula sa parehong basehan ng hold reason; blangko kapag hindi address.
            'order_missing' => $reason === 'address' ? OrderMissing::of($values, $basis['outputs'], $basis['astra'], app(LocationList::class)->exactLocations()) : '',
            'order_province' => $values['PROVINCE'], 'order_city' => $values['CITY'], 'order_barangay' => $values['BARANGAY'], 'order_address' => $values['ADDRESS'],
            'order_name' => $values['FULL NAME'], 'order_phone' => $values['PHONE NUMBER'],
            'order_encode_state' => $latest ? self::state($latest) : 'none',
        ];
    }

    /**
     * Ang kalagayan ng encode ng isang order_encodes row: none (upload lang), queued, running (tumatakbo ang encode, o si
     * Astra ay naka-queue o tumatakbo pa), done, failed.
     */
    public static function state(OrderEncode $o): string
    {
        $encode = (array) ($o->input['encode'] ?? []);
        $state = match (true) {
            $o->status === 'uploaded' => 'none',
            $o->status === 'queued' => !empty($encode['started_at']) ? 'running' : 'queued',
            $o->status === 'done' && !empty($encode['astra_queued']) && empty($o->input['astra']) => 'running',
            $o->status === 'failed' => 'failed',
            default => 'done',
        };
        // Nawalang job (patay ang worker): ang hindi na gumalaw nang STALE_MINUTES ay failed, kaya maaaring i-queue ulit ang row.
        $stale = $o->updated_at && $o->updated_at->lt(now()->subMinutes(self::STALE_MINUTES));

        return in_array($state, ['queued', 'running'], true) && $stale ? 'failed' : $state;
    }

    /** Binabanggit ba ng teksto (ang graph at botfields ng flow) ang isang order_* variable: kung hindi, walang binabasa. */
    public static function named(string $text): bool
    {
        return (bool) preg_match('/order[\s_]+(row[\s_]+id|status|checker|hold[\s_]+reason|missing|province|city|barangay|address|name|phone|encode[\s_]+state)/i', $text);
    }

    /**
     * Ang basehan ng hold reason at ng order_missing: null kapag final ang row o hindi pa na-encode. Ang resulta ng huling
     * encode (at ni Astra) kapag mayroon; kung wala (hal. row ng import o ng night run), ang HOLD sa AI ANALYZE at ang
     * APP SCRIPT CHECKER ng row.
     * @return array{outputs: array<string, mixed>, astra: ?array}|null
     */
    private static function basis(MacroOutput $row): ?array
    {
        if (FlowEncode::final($row)) return null;
        $encoded = OrderEncode::where('macro_output_id', $row->id)->where('mode', 'live')->where('status', 'done')->whereNotNull('outputs')->orderByDesc('id')->first();
        if ($encoded && (array) $encoded->outputs) {
            return ['outputs' => (array) $encoded->outputs, 'astra' => is_array($encoded->input['astra'] ?? null) ? $encoded->input['astra'] : null];
        }
        $checker = trim((string) $row->{'APP SCRIPT CHECKER'});
        $rule = preg_match('/^\s*HOLD\s+(R\d+)/i', (string) $row->{'AI ANALYZE'}, $m) ? strtoupper($m[1]) : null;
        if ($checker === '' && $rule === null) return null;
        // Ang hold ng panuntunan ay may "TO FIX" sa checker: ang R5 (doble) ay hindi tungkol sa address. Ang code na may "Address
        // Line" (spec 322) ay laging ang basehan: ang address line ang naitatanong ng bot, kahit may ibang hold.
        $final = $rule !== null && !in_array($rule, self::ADDRESS_RULES, true) && !\App\Services\AddressLineCode::has($checker) ? '✅' : $checker;

        return ['outputs' => ['hold' => $rule ? ['rule' => $rule] : null, 'final' => $final], 'astra' => null];
    }
}
