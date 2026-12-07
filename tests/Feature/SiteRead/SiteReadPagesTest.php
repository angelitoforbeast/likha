<?php

namespace Tests\Feature\SiteRead;

use App\Services\SiteRead\PageList;
use App\Services\SiteRead\SiteReadSigning;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 360: the format of the signed `pages` list (amendment 360-1: at most 200 ids), the page-scoped mode of the
 * site_read.actors row (`<gateway>:*`), nav, the logs (a count, never the list) and the shared test vector.
 */
class SiteReadPagesTest extends SiteReadTestCase
{
    private array $logs = [];
    private array $replyQueries = [];

    protected function setUp(): void
    {
        parent::setUp();
        Event::listen(MessageLogged::class, fn (MessageLogged $m) => $this->logs[] = $m->level . ' ' . $m->message . ' ' . json_encode($m->context));
        DB::listen(function ($q) {
            if (str_contains($q->sql, 'chatbot_replies')) $this->replyQueries[] = $q->sql;
        });
    }

    private static function q(string $pages, string $rest = 'date=2026-12-05'): string
    {
        return $rest . '&pages=' . rawurlencode($pages);
    }

    /** $n distinct ids of $digits digits, strictly ascending. */
    private static function ids(int $n, int $digits = 16): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) $out[] = '1' . str_pad((string) $i, $digits - 1, '0', STR_PAD_LEFT);

        return $out;
    }

    // ---- Format ----

    #[DataProvider('sites')]
    public function test_360_well_formed_lists_pass(string $site): void
    {
        $this->onSite($site);
        foreach (['1001', '1001,1002', '99,100', '1,99999999999999999999', implode(',', self::ids(PageList::MAX, 20))] as $pages) {
            $this->okData($this->read('replies', self::q($pages)));
        }
        $this->assertSame(200, PageList::MAX, 'amendment 360-1');
        // The literal comma is the same signed text as %2C (and %2c): the canonical query decodes once and re-encodes.
        $this->okData($this->read('replies', 'date=2026-12-05&pages=1001,1002'));
        $this->okData($this->read('replies', 'date=2026-12-05&pages=1001%2c1002'));
    }

    #[DataProvider('sites')]
    public function test_360_malformed_lists_get_422_before_any_read(string $site): void
    {
        $this->onSite($site);
        $bad = ['' => 'empty', ',' => 'only a comma', '1001,' => 'trailing comma', ',1001' => 'leading comma', '1001,,1002' => 'double comma',
            '1001, 1002' => 'space', ' 1001' => 'leading space', '01001' => 'leading zero', '0' => 'zero', '1001,01002' => 'leading zero later',
            '10a1' => 'not digits', '-1001' => 'sign', '+1001' => 'plus', '1e3' => 'exponent', '1001.0' => 'dot', '１００１' => 'full-width digits',
            str_repeat('1', 21) => '21 digits', '1002,1001' => 'unsorted', '100,99' => 'text order, not numeric', '1001,1001' => 'duplicate',
            implode(',', self::ids(PageList::MAX + 1)) => 'over MAX', "1001\n" => 'line break'];
        foreach ($bad as $pages => $why) {
            $this->replyQueries = [];
            $this->assertError($this->read('replies', self::q((string) $pages)), 422, 'filters');
            $this->assertSame([], $this->replyQueries, $why);
        }
        $this->assertError($this->read('results', self::q('1002,1001', 'from=2026-12-01&to=2026-12-05')), 422, 'filters');
        $this->assertError($this->read('results', self::q(implode(',', self::ids(PageList::MAX + 1)), 'from=2026-12-01&to=2026-12-05')), 422, 'filters');
    }

    public function test_360_the_parser_alone(): void
    {
        $this->assertSame(['99', '100'], PageList::parse('99,100'));
        $this->assertSame(['9223372036854775807', '9223372036854775808', '99999999999999999999'], PageList::parse('9223372036854775807,9223372036854775808,99999999999999999999'));
        foreach ([null, 7, ['1'], '', '100,99', '1,1', str_repeat('9', 21)] as $v) $this->assertNull(PageList::parse($v), json_encode($v));
        // Ids that can't be stored in a PHP int (no writer can store them) are dropped from the integer queries.
        $this->assertSame([99, 9223372036854775807], PageList::ints(['99', '9223372036854775807', '9223372036854775808', '99999999999999999999']));
        $this->assertSame(hash('sha256', '99,100'), PageList::hash(['99', '100']));
        $this->assertSame(3, PageList::count('1,2,3'));
        $this->assertSame(PageList::MAX + 1, PageList::count(implode(',', self::ids(500))));
        $this->assertNull(PageList::count(null));
    }

    // ---- Page-scoped mode ----

    #[DataProvider('sites')]
    public function test_360_a_star_part_lets_any_actor_of_that_gateway_read_only_with_pages(string $site): void
    {
        $this->onSite($site);
        $this->actors('forbeast:*');
        foreach (['77', '9000000000000000001'] as $actor) {
            $this->okData($this->read('replies', self::q('1001'), ['actor' => $actor]));
            $this->okData($this->read('results', self::q('1001', 'from=2026-12-01&to=2026-12-05'), ['actor' => $actor]), 202);
            $this->replyQueries = [];
            $this->assertError($this->read('replies', 'date=2026-12-05', ['actor' => $actor]), 422, 'filters');
            $this->assertSame([], $this->replyQueries);
            $this->assertError($this->read('results', '', ['actor' => $actor]), 422, 'filters');
            $this->assertError($this->read('results', 'from=2026-12-01&to=2026-12-05', ['actor' => $actor]), 422, 'filters');
        }
    }

    #[DataProvider('sites')]
    public function test_360_exact_pairs_behave_as_today_and_may_send_pages(string $site): void
    {
        $this->onSite($site);
        $this->actors('forbeast:28');
        $this->replyQueries = [];
        $this->assertError($this->read('replies', self::q('1001'), ['actor' => '29']), 403, 'actor');
        $this->assertError($this->read('replies', 'date=2026-12-05', ['actor' => '29']), 403, 'actor');
        $this->assertSame([], $this->replyQueries, 'a refused actor reads nothing');
        $this->okData($this->read('replies', 'date=2026-12-05', ['actor' => '28']));
        $this->okData($this->read('replies', self::q('1001'), ['actor' => '28']));

        // Both forms in one row: the exact pair keeps whole-site reads, every other actor is page-scoped.
        $this->actors('forbeast:*,forbeast:28');
        $this->okData($this->read('replies', 'date=2026-12-05', ['actor' => '28']));
        $this->assertError($this->read('replies', 'date=2026-12-05', ['actor' => '29']), 422, 'filters');
        $this->okData($this->read('replies', self::q('1001'), ['actor' => '29']));

        // A star for the other gateway opens nothing for this one.
        $this->actors('incepxionbot:*');
        $this->assertError($this->read('replies', self::q('1001'), ['actor' => '29']), 403, 'actor');
    }

    #[DataProvider('sites')]
    public function test_360_a_malformed_part_still_refuses_everything_and_no_row_is_off(string $site): void
    {
        $this->onSite($site);
        foreach (['forbeast:**', '*:*', 'forbeast:*1', 'forbeast:1*', 'forbeast:', 'forbeast:*,', ',forbeast:*', 'forbeast: *', 'forbeast:*,bad', 'gateway:*', 'forbeast:%2A'] as $row) {
            $this->actors($row);
            $this->assertError($this->read('replies', self::q('1001')), 503, 'unavailable');
            $this->assertError($this->read('nav'), 503, 'unavailable');
        }
        $this->actors(' forbeast:* , forbeast:42 ');
        $this->okData($this->read('replies', self::q('1001'), ['actor' => '77']));
        $this->actors(null);
        $this->assertError($this->read('replies', self::q('1001'), ['actor' => '77']), 404, 'not_enabled');
    }

    #[DataProvider('sites')]
    public function test_360_nav_needs_no_pages_for_any_actor_and_refuses_them(string $site): void
    {
        $this->onSite($site);
        $this->actors('forbeast:*');
        $this->assertArrayHasKey('links', $this->okData($this->read('nav', '', ['actor' => '77'])));
        $this->assertError($this->read('nav', 'pages=1001', ['actor' => '77']), 422, 'filters');
        $this->actors('forbeast:42');
        $this->assertError($this->read('nav', 'pages=1001'), 422, 'filters');
    }

    // ---- Logging ----

    #[DataProvider('sites')]
    public function test_360_logs_carry_the_page_count_never_the_list(string $site): void
    {
        $this->onSite($site);
        $list = '7770001112223331,7770001112223332,7770001112223333';
        $this->actors('forbeast:28');
        $this->read('replies', self::q($list), ['actor' => '29']);
        $this->actors('forbeast:*');
        $this->read('replies', self::q($list), ['actor' => '29']);
        $this->read('replies', self::q('7770001112223339,7770001112223338'), ['actor' => '29']);
        $all = implode("\n", $this->logs);
        $this->assertStringContainsString('"reason":"actor","pages":3', $all);
        $this->assertStringContainsString('"route":"replies","status":200,', $all);
        $this->assertMatchesRegularExpression('/"route":"replies","status":200,"ms":\d+,"pages":3/', $all);
        $this->assertMatchesRegularExpression('/"route":"replies","status":422,"ms":\d+,"pages":2/', $all);
        foreach (['777000111222333', PageList::hash(explode(',', $list)), substr(PageList::hash(explode(',', $list)), 0, 16), '%2C'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
    }

    // ---- Test vector shared with Forbeast 077 ----

    private const VECTOR = [
        'canonical' => 'date=2026-12-01&pages=111%2C222',
        'k' => '3795fc397f3ed97d7d3d4f004346781bfb389a4fa25c980cdf9008445b4d4946',
        'text_sha' => 'f4a10c0e973d8970adafa6e9e6da888a9dcb039d67ce680a10cab893c16f3a4e',
        'signature' => 'b5c42ac4e1fb017fef82bfbd3ee3a5d3a4fa6da5f3a8b9e73f9c0f323d2adf08',
    ];

    public function test_360_vector_the_signer_gives_the_agreed_values_for_every_comma_form(): void
    {
        $k = SiteReadSigning::key('test-root-secret');
        $this->assertSame(self::VECTOR['k'], bin2hex($k));
        foreach (['pages=111%2C222&date=2026-12-01', 'pages=111,222&date=2026-12-01', 'pages=111%2c222&date=2026-12-01'] as $raw) {
            [$canonical, $params] = SiteReadSigning::canonical($raw);
            $this->assertSame(self::VECTOR['canonical'], $canonical, $raw);
            $this->assertSame('111,222', $params['pages']);
            $text = SiteReadSigning::text('GET', '/api/gateway/site/reads/replies', $canonical, '1764547200', '00112233445566778899aabbccddeeff', '42', hash('sha256', ''));
            $this->assertSame("v1\nGET\n/api/gateway/site/reads/replies\ndate=2026-12-01&pages=111%2C222\n1764547200\n00112233445566778899aabbccddeeff\n42\n"
                . 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855', $text);
            $this->assertSame(self::VECTOR['text_sha'], hash('sha256', $text));
            $this->assertSame(self::VECTOR['signature'], SiteReadSigning::sign($k, $text));
            $this->assertSame(self::VECTOR['signature'], self::signature('test-root-secret', '/api/gateway/site/reads/replies', $raw, '1764547200', '00112233445566778899aabbccddeeff', '42'));
        }
    }

    #[DataProvider('sites')]
    public function test_360_vector_the_request_passes_the_guard_and_stops_at_its_future_date(string $site): void
    {
        $this->onSite($site);
        $this->travelTo(\Carbon\Carbon::createFromTimestamp(1764547200));
        foreach (['pages=111%2C222&date=2026-12-01', 'pages=111,222&date=2026-12-01'] as $raw) {
            $this->useRecordingCache();
            $r = $this->send('GET', '/api/gateway/site/reads/replies?' . $raw, ['X-Site-Read-Version' => '1', 'X-Site-Read-Timestamp' => '1764547200',
                'X-Site-Read-Nonce' => '00112233445566778899aabbccddeeff', 'X-Site-Read-Actor' => '42', 'X-Site-Read-Signature' => 'v1=' . self::VECTOR['signature']]);
            $this->assertError($r, 422, 'filters');
        }
    }
}
