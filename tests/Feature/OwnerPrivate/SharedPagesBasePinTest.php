<?php

namespace Tests\Feature\OwnerPrivate;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Ang dalawang page na kahati ng item table sa column setting: /owner/private at ang section ng column settings na
 * nag-e-edit nito (ang /owner/column-settings mismo ay redirect lang papunta roon).
 * Nakapin ang buong render ng bawat isa (sha1 ng normalised na HTML) mula sa commit bago ang anumang
 * pagbabago sa item table, para mahuli agad kapag may tumagas na pagbabago papunta sa kanila.
 */
class SharedPagesBasePinTest extends OwnerPrivateTestCase
{
    /** sha1 ng normalised render ng CEO, galing sa base commit; muling na-pin nang idagdag ang PROF(1D)-M column (bagong cell at column id lang ang diff), at nang idagdag ang "tie" mark sa Item cell at ang "tie(s) resolved" na mensahe ng recompute, at ang limang delivery column ng campaigns (ad_delivered … ad_rts_pct) kasama ang "Walang ad id" at "Total ng page (ayon sa order)" na linya ng expand, ang POST at tanda ng delivery-only na campaign, at ang RTS / DEL / INT (orders) na cell na pumalit sa lima, at ang Mira RTS at Profit (Mira RTS) na column (cell, totals at ang dalawang bagong entry sa column settings), at ang limang column ng Conditional Formatting ng Mira RTS (gap, error, ratio, orders) kasama ang seeded na rule at ang pagtanggal ng hard-coded na pulang kulay, at ang Prof 1D (Mira) na column, at nang alisin ang native title na umuulit sa hover box ng compact (title attribute lang ang diff), at ang Mira RTS accuracy na column (cell, hover, column def at ang entry sa column settings), at ang presyo sa hover ng Mira RTS at ang "not enough yet" na hover ng walang-value na cell nito (hover at title lang ang diff), at ang sino at kailan sa hover ng RTS at Item Value (title at owTip lang ang diff), at ang tatlong video column ng campaigns (spec 244: video_plays_3s, video_thruplays, video_p50 sa campaigns catalog, order at default visible lang ang diff), at ang tatlong rate ng video (spec 246: hook_rate, hold_rate, hold_rate_50 sa campaigns catalog, order at default visible, ang tatlong column def at ang level ng ads table sa expand lang ang diff), at ang switcher ng creative preview (spec 254: ang template ng "N different creatives" at ang creativeModal.pick lang ang diff), at ang Days running column at ang iisang column list (spec 258: ang cell, ang days_running sa order, catalog at default visible, ang dagdag na sort/align/minw sa catalog JSON ng settings, at ang defaultCols na galing na sa OwnerPrivateColumns, whitespace lang ang iba sa mga dati nang column), at nang alisin ang x-init="init()" sa <html> (spec 261: isang item-summary kada load; ang attribute at ang comment sa itaas ng init() lang ang diff), at ang sidebar ng layout (spec 295: ang nav, top bar at palette ng <x-layout> lang ang diff; mula <main> pababa, ang pansarang </div> lang ng bagong wrapper), at ang unread script ng Likha Chat sa bawat page (spec 300: ang <script data-chat-unread> at isang blangkong linya pagkatapos ng palette lang ang diff; kapag inalis ang dalawang iyon, 224ef420… pa rin), at ang web push ng Likha Chat (spec 308: ang manifest, theme-color at apple-touch-icon sa <head> at ang app badge at notification click sa unread script lang ang diff; sa base na layout at chat-unread, 9a2d5fda… pa rin), at ang lk-content-x ng layout (spec 318: ang klase at ang dalawang rule nito sa <style> ng <x-layout> lang ang diff; sa base na layout, f64d3fe3… pa rin), at ang Claude Action kada role (spec 339, ang settings page lang: ang label na walang "(CEO)" sa tatlong kopya ng catalog at ang claude_action na inalis sa COL_CEO_ONLY lang ang diff; kapag ibinalik ang apat na iyon, ce3572c2… pa rin), at ang walang lamang field kada role sa save ng Page Summary (spec 339, amendment 2: isang linya ng script ng column list lang ang diff; kapag inalis ang linyang iyon, cc36a533… pa rin), at ang Adspent (1D) column (spec 386: ang cell, ang total, ang adspent_1d sa order, catalog, default visible, cellValueFor at defaultCols lang ang diff; kapag inalis ang mga iyon, cb5ad1ee… at 925f7062… pa rin). Spec 419: muling na-pin ang column settings nang palitan ang "Marketing" ng "Marketing Staff 1" (ang pangalan ng role sa column at sa visible_by_role) at nang madagdag ang mga bagong role sa "View nav as" na menu ng layout; iyon lang ang diff, cf3aee22... pa rin kapag ibinalik. Spec 429: muling na-pin ang column settings nang idagdag ang `html[data-nav-rail] .lk-pin-note` sa display: none na rule ng rail sa <style> ng <x-layout>; iyon lang ang diff, 6477145b... pa rin kapag ibinalik. Spec 457: re-pinned for the Pricing (AI) column (the pricing_ai cell, pricingLines(), the cellValueFor case, pricing_ai in the column list, catalog, order and default visible); without those the renders are 9d4cffe7... and 4bb6455c... again. Amendment 457-1: /owner/private re-pinned for the amber warning line (one :style ternary and two lines in pricingLines()); without them f0a2442d... again. Spec 462: /owner/column-settings/owner-private re-pinned for the Users and Settings buttons in the top bar and Company settings in the avatar menu of <x-layout> (the CEO's render); with the base layout, 57f7927b... again. */
    private const BASE = [
        '/owner/private' => 'c5b275c28703441a62a068f4a221ca70ce3ef0db',
        '/owner/column-settings/owner-private' => '6433f31bd38d3f77ad564fa61049349211c0444b',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        // Nakapirming araw: may default na petsa ang /owner/private na galing sa "ngayon".
        $this->travelTo('2026-10-08 12:00:00');
        $tables = [
            'tasks'               => ['user_id', 'status'],
            'ads_manager_reports' => ['page_name'],
            'fee_settings'        => ['setting_key', 'setting_value', 'effective_date', 'description', 'host_scope'],
        ];
        foreach ($tables as $table => $columns) {
            if (Schema::hasTable($table)) continue;
            Schema::create($table, function (Blueprint $t) use ($columns) {
                $t->id();
                foreach ($columns as $column) $t->string($column)->nullable();
                $t->timestamps();
            });
        }
    }

    /** CRLF → LF, ang root ng app (plain at JSON-escaped) at ang CSRF token → fixed na salita. */
    private function normalise(string $html): string
    {
        $html = str_replace("\r\n", "\n", $html);
        $root = rtrim(url('/'), '/');
        $html = str_replace([$root, str_replace('/', '\/', $root)], 'APPROOT', $html);
        $token = csrf_token();
        if (is_string($token) && $token !== '') $html = str_replace($token, 'CSRF', $html);

        return (string) preg_replace('/<meta name="csrf-token" content="[^"]*"/', '<meta name="csrf-token" content="CSRF"', $html);
    }

    /** @return array<string, array{0: string}> */
    public static function pages(): array
    {
        return array_map(fn (string $url) => [$url], array_combine(array_keys(self::BASE), array_keys(self::BASE)));
    }

    #[DataProvider('pages')]
    public function test_S_42_4_the_shared_owner_pages_render_byte_for_byte_as_at_the_base(string $url): void
    {
        $this->actingAs($this->user());
        $first = $this->normalise((string) $this->get($url)->assertOk()->getContent());
        // Dalawang request, parehong sagot: kung hindi, may bahagi ng page na nagbabago kada request at walang silbi ang pin.
        $this->assertSame(sha1($first), sha1($this->normalise((string) $this->get($url)->assertOk()->getContent())), 'hindi stable ang render');

        $this->assertSame(self::BASE[$url], sha1($first), "nagbago ang render ng {$url}");
    }
}
