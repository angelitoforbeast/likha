<?php

namespace Tests\Feature\OrderEncode;

use App\Models\MacroOutput;
use App\Services\OrderEncode\TelesmsOrders;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 316: ang lugar (province, city, barangay, address) at ang details (ang ITEM, PRICE at QUANTITY ng SHOP DETAILS) sa
 * body ng order sa TeleSMS (kontrata ng TeleSMS 077). Ang bawat inaasahang body ay isinulat nang buo.
 */
class TelesmsDetailsTest extends TelesmsTestCase
{
    private const SHOP = "PAGE: Page Uno\nITEM: GLOW SERUM\nPRICE: ₱998\nQUANTITY: 2";

    /** Ang body ng 314 para sa newOrder() na walang binago, hanggang cod_amount; ang ordered_at ay sa dulo. */
    private function expected(MacroOutput $row): array
    {
        return [
            'external_id' => 'likha-mo-' . $row->id,
            'source' => 'likha',
            'shop_name' => 'Page Uno',
            'customer_name' => 'Ana Cruz',
            'customer_phone' => '9171234567',
            'item' => 'Slim Tea',
            'cod_amount' => 998,
        ];
    }

    private const ORDERED_AT = ['ordered_at' => '2026-10-23T10:15:00+08:00'];

    private function body(): array
    {
        $this->sendJobs();
        $this->assertCount(1, $this->posts());

        return $this->posts()[0]->data();
    }

    public function test_s_316_1_1_the_place_fields_are_sent_trimmed(): void
    {
        $row = $this->newOrder(['PROVINCE' => '  Metro Manila ', 'CITY' => "Quezon City\n", 'BARANGAY' => ' Bungad', 'ADDRESS' => '  Blk 5 Lot 3, Sampaguita St.  ']);

        $this->assertSame($this->expected($row) + [
            'province' => 'Metro Manila',
            'city' => 'Quezon City',
            'barangay' => 'Bungad',
            'address' => 'Blk 5 Lot 3, Sampaguita St.',
        ] + self::ORDERED_AT, $this->body());
        $this->assertSame('sent', $this->state($row));
    }

    public function test_s_316_1_2_blank_place_values_are_left_out_long_ones_cut_and_invalid_utf8_scrubbed(): void
    {
        $row = $this->newOrder(['PROVINCE' => '   ', 'CITY' => str_repeat('C', 130), 'BARANGAY' => "Bgy \xFF Uno", 'ADDRESS' => str_repeat('a', 300)]);

        $this->assertSame($this->expected($row) + [
            'city' => str_repeat('C', 120),
            'barangay' => 'Bgy ? Uno',
            'address' => str_repeat('a', 255),
        ] + self::ORDERED_AT, $this->body());
    }

    public function test_s_316_1_2_multibyte_place_values_are_cut_by_character_and_trimmed_after_the_cut(): void
    {
        $row = $this->newOrder(['PROVINCE' => str_repeat('Ñ', 125), 'CITY' => '', 'BARANGAY' => str_repeat('b', 119) . '  xyz', 'ADDRESS' => null]);

        $this->assertSame($this->expected($row) + [
            'province' => str_repeat('Ñ', 120),
            'barangay' => str_repeat('b', 119),
        ] + self::ORDERED_AT, $this->body());
    }

    public function test_s_316_1_3_the_job_sends_the_address_that_encode_order_wrote_before_it_ran(): void
    {
        $row = $this->newOrder();
        MacroOutput::whereKey($row->id)->update(['PROVINCE' => 'Cebu', 'CITY' => 'Cebu City', 'BARANGAY' => 'Lahug', 'ADDRESS' => 'Blk 5']);

        $this->assertSame($this->expected($row) + [
            'province' => 'Cebu',
            'city' => 'Cebu City',
            'barangay' => 'Lahug',
            'address' => 'Blk 5',
        ] + self::ORDERED_AT, $this->body());
    }

    public function test_s_316_2_1_details_carries_the_item_price_and_quantity_lines_of_shop_details(): void
    {
        $row = $this->newOrder(['SHOP DETAILS' => self::SHOP, 'shop_details' => self::SHOP, 'PROVINCE' => 'Cebu']);

        $this->assertSame($this->expected($row) + [
            'province' => 'Cebu',
            'details' => ['ITEM' => 'GLOW SERUM', 'PRICE' => '₱998', 'QUANTITY' => '2'],
        ] + self::ORDERED_AT, $this->body());
    }

    public function test_s_316_2_2_no_internal_ai_diagnostic_chat_or_secret_column_is_ever_sent(): void
    {
        foreach (['HISTORICAL LOGS', 'RESERVE COLUMN', 'status_logs', 'waybill'] as $c) {
            if (!Schema::hasColumn('macro_output', $c)) Schema::table('macro_output', fn (Blueprint $t) => $t->text($c)->nullable());
        }
        $secret = 'tok_SECRET_9f8e7d';
        $row = $this->newOrder([
            'SHOP DETAILS' => "PAGE: Page Uno\nNOTE: call after 5 {$secret}\nITEM: GLOW SERUM\nTOKEN: {$secret}",
            'CXD' => "- Name: Ana\n- Phone Number: 09171234567 {$secret}",
            'extracted_details' => "cxd {$secret}",
            'all_user_input' => "FB NAME: Ana FB\nhello po {$secret}",
            'AI ANALYZE' => "ai remark {$secret}",
            'APP SCRIPT CHECKER' => "✅ {$secret}",
            'STATUS' => 'PROCEED',
            'botcake_psid' => '7001009988776655',
            'botcake_ad_id' => '120200000000001',
            'HISTORICAL LOGS' => "2026-10-23|staff|COD|1|2 {$secret}",
            'RESERVE COLUMN' => "reserve {$secret}",
            'status_logs' => "logs {$secret}",
            'waybill' => 'JT0000000001',
            'edited_phone_number' => true,
        ]);

        $body = $this->body();
        $this->assertSame($this->expected($row) + ['details' => ['ITEM' => 'GLOW SERUM']] + self::ORDERED_AT, $body);
        $json = json_encode($body, JSON_UNESCAPED_UNICODE);
        foreach ([$secret, '7001009988776655', '120200000000001', 'JT0000000001', 'Ana FB', 'PROCEED', 'NOTE', 'TOKEN'] as $never) {
            $this->assertStringNotContainsString($never, $json);
        }
    }

    public function test_s_316_2_3_a_long_value_is_cut_to_500_blank_and_duplicate_lines_and_other_labels_are_left_out(): void
    {
        $row = $this->newOrder(['SHOP DETAILS' => "page: Page Uno\nitem:   Glow Serum  \nPRICE:\nQUANTITY: " . str_repeat('9', 600) . "\nQUANTITY: 5\nVARIANT: red"]);

        $this->assertSame($this->expected($row) + [
            'details' => ['ITEM' => 'Glow Serum', 'QUANTITY' => str_repeat('9', 500)],
        ] + self::ORDERED_AT, $this->body());
    }

    public function test_s_316_2_3_shop_details_is_read_when_shop_details_column_with_spaces_is_empty(): void
    {
        $row = $this->newOrder(['SHOP DETAILS' => '  ', 'shop_details' => "ITEM: GLOW SERUM\nQUANTITY: 3"]);

        $this->assertSame($this->expected($row) + [
            'details' => ['ITEM' => 'GLOW SERUM', 'QUANTITY' => '3'],
        ] + self::ORDERED_AT, $this->body());
    }

    public function test_s_316_2_3_no_details_key_when_there_is_no_whitelisted_line(): void
    {
        $row = $this->newOrder(['SHOP DETAILS' => 'PAGE: Page Uno', 'shop_details' => "ITEM: ignored, SHOP DETAILS wins"]);

        $this->assertSame($this->expected($row) + self::ORDERED_AT, $this->body());
    }

    public function test_s_316_2_4_keys_are_mapped_to_the_allowed_charset_and_cut_to_40_and_at_most_40_entries_are_kept(): void
    {
        $this->assertSame([
            'Size Color main' => 'L',
            'Ship-to_date.v2' => '2026-10-24',
            str_repeat('K', 40) => 'long key',
        ], TelesmsOrders::details(
            "size/color (main): L\nShip-to_date.v2: 2026-10-24\n" . str_repeat('k', 45) . ": long key\nÑÑÑ: no key left\n",
            ['Size/Color (main)', 'Ship-to_date.v2', str_repeat('K', 45), 'ÑÑÑ'],
        ));

        $labels = array_map(fn ($i) => sprintf('L%02d', $i), range(1, 45));
        $text = implode("\n", array_map(fn ($l) => "{$l}: v{$l}", $labels));
        $out = TelesmsOrders::details($text, $labels);
        $this->assertCount(40, $out);
        $this->assertSame('vL40', $out['L40']);
        $this->assertArrayNotHasKey('L41', $out);
        foreach ($out as $k => $v) {
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9 _.-]{1,40}$/', $k);
            $this->assertIsString($v);
            $this->assertLessThanOrEqual(500, mb_strlen($v));
        }
    }

    public function test_s_316_3_1_a_telesms_before_077_that_ignores_the_new_fields_still_accepts_and_the_order_is_sent(): void
    {
        $this->answers = [[202, ['status' => 'accepted', 'id' => 77]]];
        $row = $this->newOrder(['SHOP DETAILS' => self::SHOP, 'PROVINCE' => 'Cebu', 'CITY' => 'Cebu City', 'BARANGAY' => 'Lahug', 'ADDRESS' => 'Blk 5']);

        $body = $this->body();
        $this->assertSame(['province', 'city', 'barangay', 'address', 'details'], array_values(array_diff(array_keys($body), array_keys($this->expected($row) + self::ORDERED_AT))));
        $this->assertSame('sent', $this->state($row));
    }

    public function test_s_316_3_2_a_422_naming_details_or_a_place_field_is_failed_with_the_field_names(): void
    {
        $this->answers = [[422, ['message' => 'invalid', 'errors' => ['details.QUANTITY' => ['too long'], 'province' => ['too long']]]]];
        $row = $this->newOrder(['SHOP DETAILS' => self::SHOP, 'PROVINCE' => 'Cebu']);

        $this->sendJobs();
        $this->assertSame('failed:422:details.quantity,province', $this->state($row));
    }
}
