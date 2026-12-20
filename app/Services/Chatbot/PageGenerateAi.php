<?php

namespace App\Services\Chatbot;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Spec 421 Generate: one question to the page's AI with the company's own AI keys (the key pool of /chatbot/ai-keys,
 * spec 210, else the old OpenAI key as the pool does), the answer a JSON object. The page's provider is the one its AI
 * replies use; Local (a small model for replies) gives way to OpenAI. A key that fails is marked as the pool marks it and
 * the next key is tried. Tests bind a fake in its place (no AI is ever called by a test).
 */
class PageGenerateAi
{
    /** Writing every field of a page: a capable but cheap model by default. */
    public const OPENAI_MODEL = 'gpt-4.1-mini';
    public const MAX_TOKENS = 12000;
    public const TIMEOUT = 90;

    /** Spec 450: the max output of the next ask() (null: MAX_TOKENS), set by limit() before every call. */
    public ?int $maxTokens = null;

    public function __construct(private ChatbotAiKeys $keys, private ChatbotAiSettings $settings)
    {
    }

    /** Spec 450: the max output tokens of the next ask(); null for MAX_TOKENS. */
    public function limit(?int $tokens): static
    {
        $this->maxTokens = $tokens;

        return $this;
    }

    /** [provider, model] the page's Generate uses. @return array{0: string, 1: string} */
    public function choice(string $page): array
    {
        $row = $this->settings->row($page);
        $provider = in_array($row['provider'], ['anthropic', 'deepseek'], true) && $this->keys->usable($row['provider']) ? $row['provider'] : ChatbotAiProviders::OPENAI;
        $model = match ($provider) {
            'anthropic' => (string) ($row['anthropic_model'] ?: ChatbotAiProviders::option('anthropic', 'model', 'claude-haiku-4-5')),
            'deepseek' => (string) ($row['deepseek_model'] ?: ChatbotAiProviders::option('deepseek', 'model', 'deepseek-chat')),
            default => (string) (config('services.chatbot.generate_model') ?: self::OPENAI_MODEL),
        };

        return [$provider, $model];
    }

    /**
     * @return array{ok: bool, answer?: array, error?: string, provider: string, model: string, tokens_in: ?int, tokens_out: ?int}
     */
    public function ask(string $page, string $system, string $user): array
    {
        [$provider, $model] = $this->choice($page);
        $base = ['provider' => $provider, 'model' => $model, 'tokens_in' => null, 'tokens_out' => null];
        $refs = $this->keys->usable($provider);
        if (!$refs) return $base + ['ok' => false, 'error' => 'No AI key is set up for ' . ChatbotAiProviders::label($provider) . '. Add one in AI keys.'];

        $messages = [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]];
        $error = 'The AI did not answer.';
        $max = $this->maxTokens ?? self::MAX_TOKENS;
        foreach (array_slice($refs, 0, 3) as $ref) {
            $r = ChatbotAiWire::request($provider, $ref['secret'], $model, $messages, $max);
            if ($provider === ChatbotAiProviders::OPENAI) $r['body']['response_format'] = ['type' => 'json_object'];
            try {
                $res = Http::withHeaders(array_diff_key($r['headers'], ['Accept' => 1]))->acceptJson()->connectTimeout(5)->timeout(self::TIMEOUT)
                    ->withoutRedirecting()->post($r['url'], $r['body']);
            } catch (ConnectionException) {
                $this->keys->failed($ref, 'failing');
                $error = ChatbotAiProviders::label($provider) . ' did not answer in time.';
                continue;
            } catch (Throwable $e) {
                report(new \RuntimeException('page generate: AI call failed: ' . \App\Boardroom\Support\Secrets::safeMessage($e->getMessage(), [$ref['secret']])));
                continue;
            }
            $out = ChatbotAiWire::read($provider, $res->status(), (string) $res->body(), $ref['secret']);
            $base['tokens_in'] = $out['prompt_tokens'];
            $base['tokens_out'] = $out['completion_tokens'];
            if (!$out['ok']) {
                if (in_array($out['kind'], ChatbotAiWire::KEY_KINDS, true) || $out['kind'] === 'failing') { $this->keys->failed($ref, $out['kind']); $error = (string) $out['error']; continue; }

                return $base + ['ok' => false, 'error' => (string) ($out['error'] ?: $error)];
            }
            $this->keys->succeeded($ref);
            $answer = json_decode(self::json($out['text']), true);

            return is_array($answer) ? $base + ['ok' => true, 'answer' => $answer] : $base + ['ok' => false, 'error' => 'The AI answer could not be read. Try again.'];
        }

        return $base + ['ok' => false, 'error' => $error];
    }

    /** The JSON object in an answer (a model may wrap it in a code fence or a sentence). */
    private static function json(string $text): string
    {
        $text = ChatbotAiProviders::withoutThink($text);
        $a = strpos($text, '{');
        $b = strrpos($text, '}');

        return $a === false || $b === false ? $text : substr($text, $a, $b - $a + 1);
    }
}
