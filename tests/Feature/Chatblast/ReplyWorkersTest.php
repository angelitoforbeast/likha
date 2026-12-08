<?php

namespace Tests\Feature\Chatblast;

use Tests\TestCase;

/**
 * Spec 361 (S-361.3): customer replies (chatbot-high) have their own Horizon supervisor, so the sequence queue (chatbot)
 * can never take their workers through the auto balancer. Min and max of the reply supervisor come from
 * HORIZON_CHATBOT_HIGH_MIN (8) and HORIZON_CHATBOT_HIGH_MAX (16); the chatbot supervisor keeps HORIZON_CHATBOT_MAX.
 */
class ReplyWorkersTest extends TestCase
{
    private const KEYS = ['HORIZON_CHATBOT_HIGH_MIN', 'HORIZON_CHATBOT_HIGH_MAX', 'HORIZON_CHATBOT_MAX'];

    /** @var array<string, string|false> */
    private array $saved = [];

    protected function tearDown(): void
    {
        foreach ($this->saved as $key => $value) {
            if ($value === false) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                putenv("$key=$value");
                $_ENV[$key] = $_SERVER[$key] = $value;
            }
        }
        parent::tearDown();
    }

    private function env(array $vars): void
    {
        foreach ($vars as $key => $value) {
            if (!array_key_exists($key, $this->saved)) $this->saved[$key] = getenv($key);
            if ($value === null) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
                continue;
            }
            putenv("$key=$value");
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
    }

    private function horizon(): array
    {
        return require config_path('horizon.php');
    }

    public function test_S_361_3_replies_have_their_own_supervisor_apart_from_the_sequences(): void
    {
        $this->env(array_fill_keys(self::KEYS, null));
        $h = $this->horizon();
        $high = $h['defaults']['chatbot-high'] ?? null;
        $chatbot = $h['defaults']['chatbot'];

        $this->assertIsArray($high, 'a chatbot-high supervisor');
        $this->assertSame(['chatbot-high'], $high['queue']);
        $this->assertSame([8, 16], [$high['minProcesses'], $high['maxProcesses']]);
        // No balanced supervisor holds chatbot-high together with chatbot: the balancer can never give its workers away.
        foreach ($h['defaults'] as $name => $s) {
            $queues = (array) $s['queue'];
            $this->assertFalse(in_array('chatbot-high', $queues, true) && in_array('chatbot', $queues, true), $name);
        }
        $this->assertSame(['chatbot'], $chatbot['queue']);
        $this->assertSame(40, $chatbot['maxProcesses']);
        // The other settings as they were.
        foreach (['connection', 'balance', 'autoScalingStrategy', 'balanceMaxShift', 'balanceCooldown', 'maxTime', 'maxJobs', 'memory', 'tries', 'timeout', 'nice', 'sleep'] as $k) {
            $this->assertSame($chatbot[$k], $high[$k], $k);
        }
        // Both run in every environment, production included.
        $this->assertArrayHasKey('chatbot-high', $h['environments']['*']);
        $this->assertArrayHasKey('chatbot', $h['environments']['*']);
        $this->assertSame(['chatbot-high'], config('horizon.defaults.chatbot-high.queue'));
    }

    public function test_S_361_3_the_reply_supervisor_reads_its_own_env_keys(): void
    {
        $this->env(['HORIZON_CHATBOT_HIGH_MIN' => '12', 'HORIZON_CHATBOT_HIGH_MAX' => '30', 'HORIZON_CHATBOT_MAX' => '20']);
        $h = $this->horizon()['defaults'];

        $this->assertSame([12, 30], [$h['chatbot-high']['minProcesses'], $h['chatbot-high']['maxProcesses']]);
        $this->assertSame(20, $h['chatbot']['maxProcesses']);
    }
}
