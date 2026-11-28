<?php

namespace App\Services\OrderEncode;

use App\Models\AppSetting;
use App\Services\Chatbot\FlowGraph;
use App\Services\PageSettings;
use Throwable;

/**
 * Ang config ng order encode: bawat page sa page_settings (provider order_encode: mode, compare_sheet) at ang
 * global sa app_settings (mga model). Ang OpenAI key ay sa config lang.
 */
class Settings
{
    public const PROVIDER = 'order_encode';
    public const KEYS = ['mode', 'compare_sheet'];
    public const MODES = ['off', 'shadow', 'live'];

    public const MODEL_EXTRACT = 'order_encode_model_extract';
    public const MODEL_CHECKER = 'order_encode_model_checker';
    public const DEFAULT_EXTRACT = 'gpt-4o-mini';
    public const DEFAULT_CHECKER = 'gpt-5.2';

    /** improved (default) = ang mga panuntunan ng spec 135; sheet = eksaktong kopya ng dalawang script (spec 130) */
    public const RULES = 'order_encode_rules';
    public const RULE_SETS = ['improved', 'sheet'];
    /** off (default) / on: ang hold ng R5 (doble). Off: ang doble ay nasa steps lang (duplicates_seen); ang Validate ang humuhuli nito (CEO lang). */
    public const DUPLICATE_HOLD = 'order_encode_duplicate_hold';

    /** on (default) / off: ang Astra on the spot sa live na order na hindi PROCEED (kill switch, CEO lang). */
    public const SPOT_ASTRA = 'order_encode_spot_astra';
    /** id ng chatbot sequence na nagtatanong ng address; blangko = walang tanong (CEO lang). */
    public const ADDRESS_SEQUENCE = 'order_encode_address_sequence';

    /**
     * Spec 322: sino ang sumusulat at sumusuri ng Address Line 1. off (default) = gaya ng dati; shadow = ang malakas na model
     * ay tumatakbo at ang sagot ay nasa order_encodes lang; live = ang malakas na model ang sumusulat, at ang address line ay
     * isa sa mga code ng checker. Iisang setting at mga value sa bawat site.
     */
    public const ADDRESS_LINE_MODEL = 'order_encode_address_line_model';
    public const LINE_MODES = ['off', 'shadow', 'live'];

    public function __construct(private PageSettings $pages)
    {
    }

    /** off / shadow / live; anumang iba o walang setting = off. */
    public function mode(string $page): string
    {
        $mode = strtolower(trim((string) $this->pages->get($page, self::PROVIDER, 'mode')));

        return in_array($mode, self::MODES, true) ? $mode : 'off';
    }

    /** Ang id ng AFTER MACRO (compare_sheet) ng page, o null. */
    public function sheetId(string $page, string $key): ?string
    {
        $v = $this->pages->get($page, self::PROVIDER, $key);

        return $v === null ? null : FlowGraph::spreadsheetId($v);
    }

    public function modelExtract(): string
    {
        return $this->app(self::MODEL_EXTRACT, self::DEFAULT_EXTRACT);
    }

    public function modelChecker(): string
    {
        return $this->app(self::MODEL_CHECKER, self::DEFAULT_CHECKER);
    }

    /** improved o sheet; anumang iba o walang setting = improved. */
    public function rules(): string
    {
        $v = strtolower($this->app(self::RULES, 'improved'));

        return in_array($v, self::RULE_SETS, true) ? $v : 'improved';
    }

    public function duplicateHold(): bool
    {
        return strtolower($this->app(self::DUPLICATE_HOLD, 'off')) === 'on';
    }

    public function spotAstra(): bool
    {
        return strtolower($this->app(self::SPOT_ASTRA, 'on')) !== 'off';
    }

    /** off / shadow / live; anumang iba o walang setting = off. */
    public function addressLineModel(): string
    {
        $v = strtolower($this->app(self::ADDRESS_LINE_MODEL, 'off'));

        return in_array($v, self::LINE_MODES, true) ? $v : 'off';
    }

    /** Ang address line ay code ng checker (live): para sa mga sumusulat ng APP SCRIPT CHECKER. */
    public function addressLineLive(): bool
    {
        return $this->addressLineModel() === 'live';
    }

    /** Ang sequence ng tanong sa address, o null. */
    public function addressSequence(): ?int
    {
        $v = $this->app(self::ADDRESS_SEQUENCE, '');

        return ctype_digit($v) && (int) $v > 0 ? (int) $v : null;
    }

    public function key(): string
    {
        return trim((string) config('services.openai.order_encode_key'));
    }

    private function app(string $key, string $default): string
    {
        try {
            $v = trim((string) AppSetting::get($key, ''));
        } catch (Throwable) {
            $v = ''; // wala pang app_settings table (hal. sa test)
        }

        return $v !== '' ? $v : $default;
    }
}
