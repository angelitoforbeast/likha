<?php

namespace Tests\Feature\OrderEncode;

use App\Models\OrderEncode;
use App\Services\OrderEncode\FlowHook;

/** Ang switch ng spec 329 sa test: ang mga config na binasa ulit sa isang env, at isang naka-upload na row na may encode. */
trait EncodeScalingHelpers
{
    /** Ang env na binabasa ng mga config na ito; ang halaga ng makina ay ibinabalik pagkatapos ng test. */
    private const SCALING_ENV = ['ENCODE_SCALING', 'ENCODE_LIVE_MIN', 'ENCODE_LIVE_MAX', 'ENCODE_BULK_WORKERS', 'ASTRA_LIVE_MIN', 'ASTRA_LIVE_MAX',
        'ASTRA_BULK_WORKERS', 'HORIZON_CHATBOT_MAX', 'HORIZON_CHATBLAST_MAX', 'REDIS_QUEUE_BLOCK_FOR', 'REDIS_QUEUE_RETRY_AFTER', 'REDIS_QUEUE_CONNECTION',
        'REDIS_QUEUE', 'CHATBOT_QUEUE_CONNECTION', 'CHATBLAST_QUEUE_CONNECTION'];

    /** @var array<string, array{0: mixed, 1: mixed, 2: string|false}> */
    private array $envBefore = [];

    protected function keepEnv(): void
    {
        foreach (self::SCALING_ENV as $name) {
            $this->envBefore[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
            $this->env($name, null);
        }
    }

    protected function restoreEnv(): void
    {
        foreach ($this->envBefore as $name => [$env, $server, $put]) {
            if ($env === null) unset($_ENV[$name]); else $_ENV[$name] = $env;
            if ($server === null) unset($_SERVER[$name]); else $_SERVER[$name] = $server;
            putenv($put === false ? $name : "{$name}={$put}");
        }
    }

    protected function env(string $name, ?string $value): void
    {
        if ($value === null) unset($_ENV[$name], $_SERVER[$name]);
        else $_ENV[$name] = $_SERVER[$name] = $value;
        putenv($value === null ? $name : "{$name}={$value}");
    }

    /** Ang dalawang config na binasa ulit sa $state, at nakatakda sa app gaya ng config:cache. */
    protected function scaling(?string $state, array $limits = []): void
    {
        foreach ($limits as $name => $value) $this->env($name, $value);
        $this->env('ENCODE_SCALING', $state);
        $queue = require base_path('config/queue.php');
        config(['queue.encode_scaling' => $queue['encode_scaling'] ?? null, 'queue.connections.redis-encode' => $queue['connections']['redis-encode'] ?? null,
            'queue.connections.redis' => $queue['connections']['redis'], 'horizon' => require base_path('config/horizon.php')]);
    }

    /** @return array<string, array{0: ?string}> */
    public static function states(): array
    {
        return ['off' => [null], 'on' => ['on']];
    }

    /** Ang row ng Upload to macro na may naka-queue na encode ng Encode order step ($brgy: "Nowhere" = hold). */
    protected function uploaded(int $psid = 7003, string $brgy = 'Bungad', bool $astra = true): OrderEncode
    {
        $row = $this->existing(['botcake_psid' => (string) $psid, 'fb_name' => 'Ben Cruz ' . $psid]);

        return OrderEncode::create([
            'page' => self::PAGE, 'psid' => $psid, 'chat_id' => null, 'flow_id' => 5, 'run_id' => 'aabb' . $psid, 'spreadsheet_id' => FlowHook::NODE_SHEET, 'tab' => 'All Orders',
            'row_number' => null, 'mode' => 'live', 'status' => 'queued', 'macro_output_id' => $row->id,
            'input' => ['row' => [], 'node' => 'n2', 'page_id' => self::PAGE_ID, 'upload' => 'insert', 'encode' => ['node' => 'n5', 'astra' => $astra],
                'fields' => ['date' => '10:15 23-10-2026', 'page' => self::PAGE, 'name' => 'Ben Cruz ' . $psid, 'phone' => '09171234567', 'input' => 'order po',
                    'shop' => "PAGE: Page Uno\nPRICE: ₱998", 'cxd' => $this->details($brgy), 'price' => '998']],
        ]);
    }
}
