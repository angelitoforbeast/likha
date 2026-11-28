<?php

namespace Tests\Feature\OrderEncode;

use App\Models\AppSetting;
use App\Services\OrderEncode\Settings;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

/**
 * Spec 322: ang fake na OpenAI para sa dalawang model. Ang tawag na may prompt ng address line ay sinasagot ng $answers ng
 * strong() (isa-isa, ang huli ay inuulit); ang iba ay gaya ng fakeGpt (ang mahinang model ng checker). Walang tunay na tawag.
 */
trait AddressLineFakes
{
    /** @var array<int, array> ang mga request sa malakas na model, ayon sa ayos */
    protected array $strongCalls = [];

    /** @var array<int, string> ang mga prompt ng chat completions para sa address line (ang mahinang model, STEP 3 at fill_missing) */
    protected array $weakLineCalls = [];

    protected function lineModel(string $mode): void
    {
        AppSetting::set(Settings::ADDRESS_LINE_MODEL, $mode);
    }

    /** Isang sagot ng malakas na model (ang JSON ng schema). */
    protected static function line(string $line, bool $complete = true, string $missing = ''): array
    {
        return ['address_line1' => $line, 'complete' => $complete, 'missing' => $missing, 'source' => $line !== '' ? [$line] : []];
    }

    /**
     * $answers: ang mga sagot ng malakas na model, isa-isa (ang huli ay inuulit): array = ang JSON, string = hilaw na text (hal.
     * sirang JSON), int = HTTP status, 'connection' = hindi makonekta (timeout). $checker: ang mga sagot ng mahinang model ng
     * checker (gaya ng fakeGpt). Ang key at model ni Astra ay sa config (walang .env).
     */
    protected function strong(array $answers, array $checker = []): void
    {
        config(['services.openai.key' => 'sk-test-astra-key-322', 'services.openai.astra_encoder_model' => 'gpt-6-astra']);
        Http::swap(new Factory(app('events')));
        $this->strongCalls = [];
        $this->weakLineCalls = [];
        $this->tasks = [];
        $checker += ['verify' => ['province_ok' => true, 'city_ok' => true, 'barangay_ok' => true], 'name_addr' => ['full_name' => 'Ana Cruz', 'address_line1' => 'Weak Line 9']];

        Http::fake([
            'api.openai.com/v1/chat/completions' => function ($r) {
                $text = json_encode($r->data(), JSON_UNESCAPED_UNICODE);
                $isLine = str_contains($text, 'Extract Address Line 1') || str_contains($text, 'Extract only the Address Line 1');
                if ($isLine) $this->weakLineCalls[] = $text;

                return Http::response(Fixtures::chat($isLine ? 'Weak Line 7' : ''));
            },
            'api.openai.com/v1/responses' => function ($r) use ($answers, $checker) {
                $text = json_encode($r->data(), JSON_UNESCAPED_UNICODE);
                if (str_contains($text, 'You write Address Line 1 for a Philippine J&T COD parcel')) {
                    $this->strongCalls[] = $r->data();
                    $a = $answers[min(count($this->strongCalls), count($answers)) - 1] ?? self::line('');
                    if ($a === 'connection') return Http::failedConnection();
                    if (is_int($a)) return Http::response(['error' => ['message' => 'server error']], $a);

                    return Http::response(Fixtures::responses(is_string($a) ? $a : json_encode($a, JSON_UNESCAPED_UNICODE), 900, 120));
                }
                $task = match (true) {
                    str_contains($text, 'correct the PROVINCE') => 'province',
                    str_contains($text, 'correct the CITY') => 'city',
                    str_contains($text, 'correct BARANGAY') => 'barangay',
                    str_contains($text, 'province_ok') => 'verify',
                    default => 'name_addr',
                };
                $this->tasks[] = $task;

                return Http::response(Fixtures::responses(json_encode($checker[$task] ?? new \stdClass())));
            },
        ]);
    }
}
