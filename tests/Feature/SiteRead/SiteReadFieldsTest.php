<?php

namespace Tests\Feature\SiteRead;

use App\Services\Chatbot\ChatbotResults;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Log\Events\MessageLogged;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 357, case 357.6: markers in every excluded field (nested ones too) never reach the raw response of Replies or
 * Results; every allowed field has its type and null tested, and the key sets are exact (so removing or widening an
 * allowed-field list fails here).
 */
class SiteReadFieldsTest extends SiteReadTestCase
{
    private const ROW_KEYS = ['time', 'page', 'kind', 'status', 'via_label', 'text', 'text_cut', 'error_reason', 'error_http', 'error_code'];

    #[DataProvider('sites')]
    public function test_357_6_replies_rows_have_exactly_the_ten_fields_and_no_excluded_marker(string $site): void
    {
        $this->onSite($site);
        $this->page('Page Uno', '1001');
        $marker = fn (string $what) => 'MARK-' . strtoupper($what) . '-357';
        $content = [[
            'type' => 'text', 'text' => 'Visible text', 'ai_text' => $marker('ai'), 'buttons' => [['title' => $marker('button'), 'payload' => $marker('payload')]],
            'quick_replies' => [['title' => $marker('quick')]], 'sender' => $marker('sender'), 'summary' => $marker('summary'), 'nested' => ['deep' => $marker('nested')],
        ], ['type' => 'image', 'url' => 'https://' . $marker('image') . '.test/a.jpg']];
        $this->reply(['psid' => 55500011122233, 'chat_id' => 888777666, 'flow_id' => 77, 'node_id' => 'NODEMK', 'user_id' => 99, 'content' => json_encode($content),
            'status' => 'failed', 'error' => 'Botcake said "' . $marker('error') . ' (#551)" (HTTP 400)', 'raw' => '{"x":"' . $marker('raw') . '"}', 'ad_id' => $marker('ad'),
            'tags' => json_encode(['t' => $marker('tags')]), 'client_ref' => $marker('ref'), 'sequence_id' => 5, 'sequence_step' => 2]);
        $this->reply(['kind' => 'sheet', 'content' => json_encode(['sheet' => $marker('sheet'), 'tab' => $marker('tab'), 'row' => [$marker('cell')]]), 'via' => null]);
        $this->reply(['kind' => 'manual', 'via' => 'forbeast', 'route' => 'incepxion', 'content' => json_encode([['type' => 'text', 'text' => 'Manual']]), 'user_id' => 99]);
        $this->reply(['kind' => 'weird', 'via' => 'incepxionbot', 'page_id' => 4040]);

        $r = $this->read('replies', 'date=2026-12-05');
        $raw = $r->getContent();
        foreach (['AI', 'BUTTON', 'PAYLOAD', 'QUICK', 'SENDER', 'SUMMARY', 'NESTED', 'IMAGE', 'ERROR', 'RAW', 'AD', 'TAGS', 'REF', 'SHEET', 'TAB', 'CELL'] as $m) {
            $this->assertStringNotContainsString('MARK-' . $m . '-357', $raw, $m);
        }
        foreach (['55500011122233', '888777666', 'NODEMK', '"id"', 'psid', 'chat', 'flow', 'summary', 'raw', 'Manual by'] as $absent) {
            $this->assertStringNotContainsString($absent, $raw, $absent);
        }
        $rows = $this->okData($r)['rows'];
        $this->assertCount(4, $rows);
        foreach ($rows as $row) $this->assertSame(self::ROW_KEYS, array_keys($row));

        [$weird, $manual, $sheet, $send] = $rows;
        $this->assertSame(['other', 'Incepxionbot', '[Message not shown]', 'Page 4040'], [$weird['kind'], $weird['via_label'], $weird['text'], $weird['page']]);
        $this->assertSame(['manual', 'Incepxion', 'Manual'], [$manual['kind'], $manual['via_label'], $manual['text']]);
        $this->assertSame(['sheet', null, '[Sheet row]'], [$sheet['kind'], $sheet['via_label'], $sheet['text']]);
        $this->assertSame([
            'time' => '2026-12-05T09:00:00+08:00', 'page' => 'Page Uno', 'kind' => 'send', 'status' => 'failed', 'via_label' => 'Botcake',
            'text' => "Visible text\n[Image]", 'text_cut' => false, 'error_reason' => 'botcake_refused', 'error_http' => 400, 'error_code' => 551,
        ], $send);
        // Types and nulls.
        foreach ($rows as $row) {
            $this->assertIsString($row['time']);
            $this->assertIsString($row['page']);
            $this->assertIsString($row['kind']);
            $this->assertIsString($row['status']);
            $this->assertTrue($row['via_label'] === null || is_string($row['via_label']));
            $this->assertIsString($row['text']);
            $this->assertIsBool($row['text_cut']);
            $this->assertTrue($row['error_reason'] === null || is_string($row['error_reason']));
            $this->assertTrue($row['error_http'] === null || is_int($row['error_http']));
            $this->assertTrue($row['error_code'] === null || is_int($row['error_code']));
        }
        $this->assertNull($sheet['error_reason']);
        $this->assertNull($sheet['error_http']);
        $this->assertNull($sheet['error_code']);
    }

    #[DataProvider('sites')]
    public function test_357_6_a_stored_route_that_isnt_a_config_key_is_never_shown_and_a_bad_page_name_fails_whole(string $site): void
    {
        $this->onSite($site);
        $this->reply(['via' => 'forbeast', 'route' => 'MARK Route <b>']);
        $this->reply(['via' => 'forbeast', 'route' => 'incepxion']);
        $rows = $this->okData($this->read('replies', 'date=2026-12-05'))['rows'];
        $this->assertSame(['Incepxion', 'Forbeast'], array_column($rows, 'via_label'));
        // A page name that isn't valid UTF-8: the whole answer is refused (no partial rows, no framework 500).
        $this->page("Bad \xff name", '1001');
        $this->assertError($this->read('replies', 'date=2026-12-05'), 503, 'unavailable');
    }

    /** A stored copy with every field the staff screen has, each excluded one carrying a marker. */
    public static function markedCopy(string $builtAt = '2026-12-05T09:55:00+08:00'): array
    {
        $funnel = ['chats' => 10, 'sent' => 9, 'customers_sent' => 8, 'replied' => 5, 'orders' => 3, 'delivered' => 2, 'rts' => 1, 'in_transit' => 0, 'other' => 0, 'unmatched' => 0,
            'replied_pct' => 55.6, 'orders_pct' => 33.3, 'delivered_pct' => null, 'rts_pct' => 0, 'median_reply_seconds' => 40, 'EXTRA' => 'MARK-FUNNEL-EXTRA'];
        $pageTotal = ['sent' => 9, 'customers_sent' => 8, 'replied' => 5, 'orders' => 3, 'main_flow' => 2, 'after_sequence' => 1, 'delivered' => 2,
            'replied_pct' => 55.6, 'orders_pct' => null, 'main_flow_pct' => 66.7, 'after_sequence_pct' => 33.3, 'delivered_pct' => 66.7];

        return ['built_at' => $builtAt, 'out' => [
            'filters' => ['page_id' => '1001', 'from' => '2026-11-29', 'to' => '2026-12-05', 'flow_id' => null, 'version_id' => null, 'via' => null, 'page' => 'MARK-FILTERS', 'flow' => null],
            'funnel' => $funnel,
            'by_via' => ['botcake' => $funnel, 'forbeast' => $funnel, 'evil' => ['x' => 'MARK-VIA-EVIL']],
            'by_page' => ['rows' => [['page_id' => '98765432101', 'page' => 'Page Uno'] + $pageTotal], 'total' => $pageTotal],
            'by_message' => [['flow_id' => 4321, 'flow' => 'Main flow', 'node' => 'MARK-NODE', 'botfield' => 'MARK-BOTFIELD', 'label' => 'Greeting', 'version' => 5555,
                'changed_on' => '2026-11-30', 'value' => 'MARK-VALUE template text', 'active' => true, 'sent' => 4, 'replied' => 2, 'orders' => 1, 'delivered' => 1,
                'replied_pct' => 50.0, 'median_reply_seconds' => null]],
            'by_step' => [['sequence_id' => 6789, 'step' => 2, 'sequence' => 'Follow up', 'sent' => 3, 'replied' => 1, 'unsubscribed' => 0, 'orders' => 1, 'delivered' => 0, 'replied_pct' => null]],
            'by_ad' => [['ad_id' => 'MARK-ADID-120000', 'name' => 'Holiday ad', 'chats' => 4, 'orders' => 1, 'delivered' => 1], ['ad_id' => 'x', 'name' => null, 'chats' => 1, 'orders' => 0, 'delivered' => 0]],
            'versions' => [['id' => 12, 'at' => '2026-11-30 10:00', 'by' => 'MARK-STAFF-NAME', 'note' => 'MARK-NOTE']],
            'compare' => ['kind' => 'flow', 'a' => ['label' => ['note' => 'MARK-COMPARE']]],
        ]];
    }

    #[DataProvider('sites')]
    public function test_357_6_results_return_only_the_allowed_fields(string $site): void
    {
        $this->onSite($site);
        Cache::put('chatbot-results:copy:v3:' . ChatbotResults::requestId([]), self::markedCopy(), 3600);
        $r = $this->read('results');
        $raw = $r->getContent();
        foreach (['MARK-', '98765432101', '4321', '5555', '6789', '"page_id"', '"flow_id"', '"sequence_id"', '"ad_id"', '"value"', '"note"', '"by"', '"botfield"',
            '"node"', '"active"', '"compare"', '"filters"', '"evil"', 'EXTRA'] as $m) {
            $this->assertStringNotContainsString($m, $raw, $m);
        }
        $d = $this->okData($r);
        $this->assertSame(['funnel', 'by_via', 'by_page', 'by_message', 'by_step', 'by_ad', 'versions', 'built_at'], array_keys($d));
        $this->assertSame(['chats', 'sent', 'customers_sent', 'replied', 'orders', 'delivered', 'rts', 'in_transit', 'other', 'unmatched',
            'replied_pct', 'orders_pct', 'delivered_pct', 'rts_pct'], array_keys($d['funnel']));
        $this->assertSame(['botcake', 'forbeast'], array_keys($d['by_via']));
        $this->assertSame(['rows', 'total'], array_keys($d['by_page']));
        $this->assertSame(['page', 'sent', 'customers_sent', 'replied', 'orders', 'main_flow', 'after_sequence', 'delivered', 'replied_pct', 'orders_pct',
            'main_flow_pct', 'after_sequence_pct', 'delivered_pct'], array_keys($d['by_page']['rows'][0]));
        $this->assertSame(['flow', 'label', 'changed_on', 'sent', 'replied', 'orders', 'delivered', 'replied_pct', 'median_reply_seconds'], array_keys($d['by_message'][0]));
        $this->assertSame(['sequence', 'step', 'sent', 'replied', 'unsubscribed', 'orders', 'delivered', 'replied_pct'], array_keys($d['by_step'][0]));
        $this->assertSame([['name' => 'Holiday ad', 'chats' => 4, 'orders' => 1, 'delivered' => 1], ['name' => null, 'chats' => 1, 'orders' => 0, 'delivered' => 0]], $d['by_ad']);
        $this->assertSame([['id' => 12, 'at' => '2026-11-30 10:00']], $d['versions']);
        $this->assertSame('2026-12-05T09:55:00+08:00', $d['built_at']);
        $this->assertNull($d['funnel']['delivered_pct']);
        $this->assertSame(55.6, $d['funnel']['replied_pct']);
        $this->assertSame(0, $d['funnel']['rts_pct']);
        $this->assertNull($d['by_message'][0]['median_reply_seconds']);
    }

    #[DataProvider('sites')]
    public function test_357_6_a_results_field_of_the_wrong_type_answers_503_never_a_partial_copy(string $site): void
    {
        $this->onSite($site);
        $key = 'chatbot-results:copy:v3:' . ChatbotResults::requestId([]);
        $bad = [
            fn (array $c) => array_replace_recursive($c, ['out' => ['funnel' => ['sent' => '9']]]),
            fn (array $c) => array_replace_recursive($c, ['out' => ['by_page' => ['rows' => [['page' => 1001]]]]]),
            fn (array $c) => array_replace_recursive($c, ['out' => ['by_step' => [['sequence' => null]]]]),
            fn (array $c) => array_replace_recursive($c, ['out' => ['by_ad' => [['name' => ['nested' => 'MARK']]]]]),
            fn (array $c) => array_replace_recursive($c, ['out' => ['funnel' => ['replied_pct' => 'NaN']]]),
            fn (array $c) => array_replace($c, ['built_at' => 'not a time']),
            function (array $c) { unset($c['out']['funnel']); return $c; },
            function (array $c) { $c['out']['by_message'] = ['a' => $c['out']['by_message'][0]]; return $c; },
            function (array $c) { $c['out']['by_message'] = array_fill(0, 301, $c['out']['by_message'][0]); return $c; },
        ];
        foreach ($bad as $i => $change) {
            Cache::put($key, $change(self::markedCopy()), 3600);
            $this->assertError($this->read('results'), 503, 'unavailable');
        }
    }

    #[DataProvider('sites')]
    public function test_357_6_a_rejected_results_copy_logs_the_reason_and_field_never_a_value(string $site): void
    {
        $this->onSite($site);
        $logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$logs) {
            if ($m->message === 'site read results copy rejected') $logs[] = [$m->level, $m->context];
        });
        $key = 'chatbot-results:copy:v3:' . ChatbotResults::requestId([]);
        $cases = [
            [fn (array $c) => array_replace_recursive($c, ['out' => ['funnel' => ['sent' => 'VALUE-MARK-9']]]), 'wrong_type', 'funnel.sent'],
            [fn (array $c) => array_replace_recursive($c, ['out' => ['by_page' => ['rows' => [['page' => 1001]]]]]), 'wrong_type', 'by_page.rows[].page'],
            [fn (array $c) => array_replace_recursive($c, ['out' => ['by_via' => ['forbeast' => 'VALUE-MARK']]]), 'not_an_object', 'by_via.forbeast'],
            [fn (array $c) => array_replace($c, ['built_at' => 'VALUE-MARK time']), 'wrong_type', 'built_at'],
            [function (array $c) { $c['out']['by_message'] = ['a' => $c['out']['by_message'][0]]; return $c; }, 'not_a_list', 'by_message'],
            [function (array $c) { $c['out']['by_message'] = array_fill(0, 301, $c['out']['by_message'][0]); return $c; }, 'over_cap', 'by_message (MAX_ROWS 300)'],
            [function (array $c) { $c['out']['versions'] = array_fill(0, 51, $c['out']['versions'][0]); return $c; }, 'over_cap', 'versions (MAX_VERSIONS 50)'],
        ];
        foreach ($cases as [$change, $reason, $field]) {
            $logs = [];
            Cache::put($key, $change(self::markedCopy()), 3600);
            $this->assertError($this->read('results'), 503, 'unavailable');
            $this->assertSame([['warning', ['reason' => $reason, 'field' => $field]]], $logs, $field);
            $this->assertStringNotContainsString('MARK', json_encode($logs));
            $this->assertStringNotContainsString('1001', json_encode($logs));
        }
        // Exactly at the caps passes, with no warning.
        $logs = [];
        $c = self::markedCopy();
        $c['out']['by_message'] = array_fill(0, 300, $c['out']['by_message'][0]);
        $c['out']['versions'] = array_fill(0, 50, $c['out']['versions'][0]);
        Cache::put($key, $c, 3600);
        $this->okData($this->read('results'));
        $this->assertSame([], $logs);
    }
}
