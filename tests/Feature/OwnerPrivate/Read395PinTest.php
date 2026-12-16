<?php

namespace Tests\Feature\OwnerPrivate;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 395 S-395.1: the Marketing Summary (/owner/private) answers are byte-for-byte what they were before the read
 * parts moved to App\Services\OwnerPrivate\OwnerPrivateRead. The fixtures in fixtures/395 were written on the code
 * before the move (aad91c4c) with OWNER_PRIVATE_395_PIN=write, on the spec 326 dataset (SummaryDaysTestCase, clock
 * frozen). Every GET the page and its sub-pages call is here, for the roles that see it and one that doesn't.
 *
 * Each case keeps the status, the Content-Type and the exact body. Two kinds of answer can't be kept whole:
 * - /owner/private/data and /owner/private/daily/data stop on sqlite (MySQL temporary tables). For them the case keeps
 *   every SQL statement with its bindings up to that point, and the body; daily/data's error answer names the file and
 *   line it stopped at, so its `file` and `trace` are left out (they are the only part that names the source file).
 * - The HTML pages carry the session's CSRF token, which is new for every test; it is replaced by a fixed word.
 */
class Read395PinTest extends SummaryDaysTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        // The layout's task badge on every page.
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
    }

    /** Bodies up to this many bytes are kept whole in the fixture. */
    private const WHOLE = 65536;

    /** name => [role, method path, query, scenario, sql] */
    public static function cases(): array
    {
        $r30 = ['start_date' => self::START, 'end_date' => self::END];
        $r7 = ['start_date' => '2026-11-22', 'end_date' => self::END];
        $r1 = ['start_date' => self::END, 'end_date' => self::END];

        return [
            'index-ceo' => ['CEO', '/owner/private', [], null, false],
            'index-ceo-as-marketing' => ['CEO', '/owner/private', ['view_as' => 'marketing'], null, false],
            'index-moic' => ['Marketing - OIC', '/owner/private', [], null, false],
            'index-marketing' => ['Marketing', '/owner/private', [], null, false],
            'index-sales' => ['Sales', '/owner/private', [], null, false],
            'items-ceo-30' => ['CEO', '/owner/private/item-summary', $r30, null, false],
            'items-ceo-30-refresh' => ['CEO', '/owner/private/item-summary', $r30 + ['refresh' => 1], null, false],
            'items-ceo-30-async' => ['CEO', '/owner/private/item-summary', $r30 + ['async' => 1, 'for' => 'owner_private'], null, false],
            'items-ceo-30-as-marketing' => ['CEO', '/owner/private/item-summary', $r30 + ['view_as' => 'marketing'], null, false],
            'items-marketing-30' => ['Marketing', '/owner/private/item-summary', $r30, null, false],
            'items-moic-7' => ['Marketing - OIC', '/owner/private/item-summary', $r7 + ['async' => 1], null, false],
            'items-ceo-1' => ['CEO', '/owner/private/item-summary', $r1, null, false],
            'items-ceo-30-partial' => ['CEO', '/owner/private/item-summary', $r30 + ['partial_date' => self::TODAY], null, false],
            'items-ceo-rts-save' => ['CEO', '/owner/private/item-summary', $r30, 'saveRts', false],
            'items-sales' => ['Sales', '/owner/private/item-summary', $r30, null, false],
            'data-ceo' => ['CEO', '/owner/private/data', $r1 + ['page_name' => 'all', 'refresh' => 1], null, true],
            'data-marketing' => ['Marketing', '/owner/private/data', $r7 + ['page_name' => 'Pahina Alpha'], null, true],
            'data-sales' => ['Sales', '/owner/private/data', $r1, null, false],
            'range-ceo-alpha' => ['CEO', '/owner/private/page-range-breakdown', $r30 + ['page_key' => 'pahina alpha'], null, false],
            'range-ceo-beta-7' => ['CEO', '/owner/private/page-range-breakdown', $r7 + ['page_key' => 'pahina beta'], null, false],
            'range-marketing-gamma' => ['Marketing', '/owner/private/page-range-breakdown', $r30 + ['page_key' => 'pahina gamma'], null, false],
            'range-ceo-no-page' => ['CEO', '/owner/private/page-range-breakdown', $r30, null, false],
            'range-sales' => ['Sales', '/owner/private/page-range-breakdown', $r30 + ['page_key' => 'pahina alpha'], null, false],
            'breakdown-matrix-ceo' => ['CEO', '/owner/private/breakdown', $r30, null, false],
            'breakdown-matrix-items' => ['CEO', '/owner/private/breakdown', $r7 + ['items' => ['1 x Zorblat Lamp']], null, false],
            'breakdown-page-ceo' => ['CEO', '/owner/private/breakdown', $r30 + ['page_key' => 'pahina alpha'], null, false],
            'breakdown-page-marketing' => ['Marketing', '/owner/private/breakdown', $r30 + ['page_key' => 'pahina beta', 'view_as' => 'marketing'], null, false],
            'breakdown-sales' => ['Sales', '/owner/private/breakdown', $r30, null, false],
            'logs-ceo' => ['CEO', '/owner/private/edit-logs', [], 'saveBoth', false],
            'logs-ceo-filtered' => ['CEO', '/owner/private/edit-logs', ['page' => 'Pahina Alpha', 'scope' => 'rts', 'changed_only' => 1, 'source' => 'owner_private'], 'saveBoth', false],
            'logs-moic' => ['Marketing - OIC', '/owner/private/edit-logs', ['item' => 'Lamp'], 'saveBoth', false],
            'logs-marketing' => ['Marketing', '/owner/private/edit-logs', [], 'saveBoth', false],
            'daily-ceo' => ['CEO', '/owner/private/daily', [], null, false],
            'daily-marketing' => ['Marketing', '/owner/private/daily', [], null, false],
            'daily-data-ceo' => ['CEO', '/owner/private/daily/data', $r7, null, true],
            'daily-data-moic' => ['Marketing - OIC', '/owner/private/daily/data', $r7, null, false],
        ];
    }

    #[DataProvider('cases')]
    public function test_S_395_1_the_page_answers_as_before(string $role, string $path, array $query, ?string $scenario, bool $sql): void
    {
        $this->seedDataset();
        if ($scenario === 'saveBoth') {
            $this->saveRts();
            $this->saveCogs();
        } elseif ($scenario) {
            $this->{$scenario}();
        }
        Cache::flush();
        $email = strtolower(str_replace([' ', '-'], '', $role)) . '-pin@example.test';
        $this->actingAs(User::where('email', $email)->first() ?? $this->user($role, $email));

        if ($sql) {
            DB::flushQueryLog();
            DB::enableQueryLog();
        }
        $res = $this->get($path . ($query ? '?' . http_build_query($query) : ''));
        $got = [
            'status' => $res->getStatusCode(),
            'type' => (string) $res->headers->get('Content-Type'),
            'body' => self::stable((string) $res->getContent()),
        ];
        // A large page is kept as its length and SHA-256 (the fixtures stay small); write the fixtures on the old code to see a diff.
        if (strlen($got['body']) > self::WHOLE) $got['body'] = 'sha256:' . hash('sha256', $got['body']) . ' bytes:' . strlen($got['body']);
        if ($sql) {
            DB::disableQueryLog();
            $log = array_values(array_filter(DB::getQueryLog(), fn ($l) => !preg_match('/pragma_table_xinfo|sqlite_master|information_schema/', $l['query'])));
            $got['sql'] = array_map(fn ($l) => [$l['query'], array_map(fn ($b) => is_object($b) ? (string) $b : $b, $l['bindings'])], $log);
        }

        $file = __DIR__ . '/fixtures/395/' . $this->dataName() . '.json';
        if (getenv('OWNER_PRIVATE_395_PIN') === 'write') {
            @mkdir(dirname($file), 0777, true);
            file_put_contents($file, json_encode($got, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
            $this->markTestSkipped('fixture written');
        }
        $want = json_decode((string) file_get_contents($file), true);
        $this->assertSame($want['status'], $got['status']);
        $this->assertSame($want['type'], $got['type']);
        $this->assertSame($want['body'], $got['body']);
        if ($sql) $this->assertSame($want['sql'], $got['sql']);
    }

    /** The body without what is new on every run: the CSRF token, and the source file of daily/data's error answer. */
    private static function stable(string $body): string
    {
        $body = preg_replace('/(name="csrf-token" content=")[^"]*/', '$1CSRF', $body);
        $body = preg_replace('/(name="_token" value=")[^"]*/', '$1CSRF', $body);
        $body = preg_replace("/('X-CSRF-TOKEN'\\s*:\\s*')[^']*/", '$1CSRF', $body);
        $body = preg_replace('/("X-CSRF-TOKEN"\s*:\s*")[^"]*/', '$1CSRF', $body);
        $json = json_decode($body, true);
        if (is_array($json) && array_key_exists('error', $json) && array_key_exists('trace', $json)) {
            unset($json['file'], $json['trace']);
            $body = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return $body;
    }
}
