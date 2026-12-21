<?php

namespace App\Services\Chatbot;

use App\Models\PageSetting;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Spec 456: the fixed texts of Generate (GenerateTemplate's language): Main Flow, Main Flow 2, Fill-Up Form, Loop 3 Form,
 * Seq 1-20, Loop 1/2/3 prompts (one text per price mode where the staff tool rewrites a section), the partials, the
 * follow-ups' default CTAs and the two AI questions. Amendment 456-1: one set, the house set, for every company.
 *
 * Storage (no new table): the repo data file resources/generate/house.json (extracted from the staff tool, wording kept)
 * is the base; a platform admin's edit on Platform > Default page content is a page_settings row of the reserved `_all`
 * page (as DefaultFlows), provider PROVIDER, key `house.<entry>` ("@mode" written ".mode."), and wins over the file. A
 * save of the file's own text, or Reset, makes the row inactive (history kept) so the file's text is used again.
 */
final class GenerateTemplates
{
    public const SET = 'house';
    public const PAGE = Company::ALL_PAGE;
    public const PROVIDER = 'generate_template';
    /** Amendment 456-7 (7): a template's size in bytes (UTF-8), under the 64 KB text column: a bold letter or emoji is 4. */
    public const MAX = 60_000;

    /** The texts of the data file, read once per process. @var array<string, mixed>|null */
    private static ?array $file = null;

    /** @return array<string, mixed> the data file (set, label, source_hashes, loop_keys, entries) */
    public static function file(): array
    {
        return self::$file ??= json_decode((string) file_get_contents(resource_path('generate/' . self::SET . '.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /** Every entry as Generate uses it: the admins' text where one is saved, else the file's. @return array<string, string> */
    public static function entries(): array
    {
        $out = self::file()['entries'];
        foreach (self::saved() as $name => $r) $out[$name] = $r['value'];

        return $out;
    }

    public static function get(string $name): string
    {
        return (string) (self::entries()[$name] ?? '');
    }

    /** A prompt for the price mode: its own text for that mode when the staff tool has one, else the base text. */
    public static function prompt(string $key, string $mode): string
    {
        $e = self::entries();

        return (string) ($e[$key . '@' . $mode] ?? $e[$key] ?? '');
    }

    /** The variables the staff tool replaces in a prompt (its LOOP_KEYS and the Pure Selling two). @return array<int, string> */
    public static function loopKeys(string $key): array
    {
        return self::file()['loop_keys'][$key] ?? [];
    }

    /** @return array<string, string> the partials, by their name without "part." */
    public static function partials(): array
    {
        $out = [];
        foreach (self::entries() as $name => $text) if (str_starts_with($name, 'part.')) $out[substr($name, 5)] = $text;

        return $out;
    }

    /** The default CTA of follow-up $n (the tool's six, in turn). */
    public static function defaultCta(int $n): string
    {
        $list = array_values(array_filter(array_map('trim', explode("\n", self::get('default.seq_cta'))), fn ($l) => $l !== ''));

        return $list ? $list[($n - 1) % count($list)] : '';
    }

    public static function key(string $name): string
    {
        return self::SET . '.' . str_replace('@', '.mode.', $name);
    }

    /** @return array<string, array{value: string, id: int}> entry name => the active admin row */
    public static function saved(): array
    {
        try {
            $rows = app(PageSettings::class)->allWithIds(self::PAGE, self::PROVIDER);
        } catch (Throwable) {
            return [];
        }
        $names = [];
        foreach (array_keys(self::file()['entries']) as $name) $names[self::key($name)] = $name;
        $out = [];
        foreach ($rows as $key => $r) if (isset($names[(string) $key])) $out[$names[(string) $key]] = ['value' => (string) $r['value'], 'id' => (int) $r['id']];

        return $out;
    }

    /**
     * Saves an admin's text of an entry. The file's own text (or an empty one) resets it. @return ?string the refusal, or
     * null when saved
     */
    public static function save(mixed $name, mixed $text, ?int $by): ?string
    {
        $name = is_string($name) ? trim($name) : '';
        $file = self::file()['entries'];
        if (!isset($file[$name])) return 'Pick a template.';
        $text = is_string($text) ? str_replace(["\r\n", "\r"], "\n", $text) : '';
        if (strlen($text) > self::MAX) return 'At most ' . number_format(self::MAX) . ' bytes (bold letters and emoji count as 4): this text has ' . number_format(strlen($text)) . '.';
        // A form post loses the text's last newline (the site trims every input): the file's text up to its trailing
        // white space is the file's text.
        if (trim($text) === '' || rtrim($text) === rtrim($file[$name])) return self::reset($name, $by);
        if (!str_starts_with($name, 'prompt_') && !str_starts_with($name, 'ai.') && ($p = GenerateTemplate::problem($text)) !== null) return 'The template cannot be read: ' . $p;
        $key = self::key($name);
        DB::transaction(function () use ($key, $text, $by) {
            $current = self::rows()->where('key', $key)->where('active', true)->lockForUpdate()->get();
            if ($current->count() === 1 && (string) $current->first()->plainValue() === $text) return;
            foreach ($current as $old) self::retire($old, $by);
            PageSetting::create(['page_name' => self::PAGE, 'provider' => self::PROVIDER, 'key' => $key, 'value' => $text,
                'is_secret' => false, 'active' => true, 'created_by' => $by]);
        });
        PageSettings::forget(self::PAGE);
        Log::notice('GENERATE_TEMPLATE_SAVED', ['entry' => $name, 'by' => $by]);

        return null;
    }

    /** Back to the data file's text (the admin row stays as history). */
    public static function reset(string $name, ?int $by): ?string
    {
        if (!isset(self::file()['entries'][$name])) return 'Pick a template.';
        DB::transaction(function () use ($name, $by) {
            foreach (self::rows()->where('key', self::key($name))->where('active', true)->lockForUpdate()->get() as $row) self::retire($row, $by);
        });
        PageSettings::forget(self::PAGE);
        Log::notice('GENERATE_TEMPLATE_RESET', ['entry' => $name, 'by' => $by]);

        return null;
    }

    /** The screen's groups of entries, in order. @return array<string, array<int, string>> */
    public static function groups(): array
    {
        $out = ['Messages' => [], 'Follow-ups' => [], 'Loop prompts' => [], 'Parts of the follow-ups' => [], 'AI questions' => []];
        foreach (array_keys(self::file()['entries']) as $name) {
            $g = match (true) {
                str_starts_with($name, 'seq_') => 'Follow-ups',
                str_starts_with($name, 'prompt_') => 'Loop prompts',
                str_starts_with($name, 'part.') || str_starts_with($name, 'default.') => 'Parts of the follow-ups',
                str_starts_with($name, 'ai.') => 'AI questions',
                default => 'Messages',
            };
            $out[$g][] = $name;
        }
        foreach ($out as &$list) natsort($list);
        unset($list);

        return array_map('array_values', $out);
    }

    /** The English name of an entry on the screen. */
    public static function label(string $name): string
    {
        [$base, $mode] = array_pad(explode('@', $name, 2), 2, null);
        $label = match (true) {
            $base === 'main_flow' => 'Main Flow',
            $base === 'main_flow_2' => 'Main Flow 2',
            $base === 'fill_up_form' => 'Fill-Up Form',
            $base === 'loop_3_form' => 'Loop 3 Form',
            (bool) preg_match('/^seq_(\d+)$/', $base, $m) => 'Seq ' . $m[1],
            (bool) preg_match('/^prompt_(\d)$/', $base, $m) => 'Loop ' . $m[1] . ' prompt (Prompt ' . $m[1] . ')',
            str_starts_with($base, 'part.') => 'Part: ' . substr($base, 5),
            $base === 'default.seq_cta' => 'Default CTAs of the follow-ups (one per line, in turn)',
            $base === 'ai.slots' => 'AI question: the slots of the messages and follow-ups',
            $base === 'ai.details' => 'AI question: the product details',
            default => $base,
        };

        return $label . ($mode !== null ? ' — ' . (GenerateOffer::MODES[$mode] ?? $mode) : '');
    }

    private static function rows()
    {
        return PageSetting::where('page_name', self::PAGE)->where('provider', self::PROVIDER);
    }

    private static function retire(PageSetting $row, ?int $by): void
    {
        $row->update(['active' => false, 'replaced_at' => now()] + ($by && Schema::hasColumn('page_settings', 'replaced_by') ? ['replaced_by' => $by] : []));
    }

    /** Tests: read the data file again. */
    public static function flush(): void
    {
        self::$file = null;
    }
}
