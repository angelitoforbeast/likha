<?php

namespace Tests\Feature\Bookings448;

use App\Http\Middleware\SiteIdentityGuard;
use App\Services\Bookings\CalendarFields;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

require_once __DIR__ . '/Bot448TestCase.php';

/**
 * Spec 448 stories 1 and 2, Raw data, Calendar fields and Preview JSON: the bot's GET raw and POST raw/fields and
 * raw/preview answer, as JSON, exactly the data the site's /bookings/raw screen is drawn from (same status), with the
 * same search, date range, flags, the CEO/Owner limit on save and reset, and Preview JSON's size limits (read only).
 */
class BotRaw448Test extends Bot448TestCase
{
    private const MAP = ['name' => 'customer_name', 'date' => 'date', 'time' => 'time', 'service' => 'service', 'staff' => 'staff'];

    /** Isabel (Cleaning, Dec 16 10:00), Marco (Filling, Dec 17 1:00 PM, Makati / GCash), Ana (Filling, Jan 5, Pasig), a block. */
    private function three(): void
    {
        $this->book(['date' => '2026-12-16', 'time' => '10:00 AM', 'staff' => 'Sofia Reyes']);
        $this->book(['date' => '2026-12-17', 'time' => '1:00 PM', 'psid' => '7002', 'customer_name' => 'Marco Diaz', 'service' => 'Filling',
            'fields' => ['preferred_branch' => 'Makati', 'payment_method' => 'GCash']]);
        $this->book(['date' => '2027-01-05', 'time' => '9:00 AM', 'psid' => '7003', 'customer_name' => 'Ana Cruz', 'service' => 'Filling', 'fields' => ['preferred_branch' => 'Pasig']]);
        $this->block(['staff' => $this->reyes->id, 'start' => '15:00', 'end' => '16:00', 'reason' => 'Seminar'])->assertCreated();
    }

    private function fieldRows(): \Illuminate\Support\Collection
    {
        return DB::table('page_settings')->where('provider', CalendarFields::PROVIDER)->orderBy('id')->get();
    }

    /** GET the site's screen and the bot's raw for the same query: the same status, the API's JSON = the screen's data. */
    private function sameScreen(array $q, ?\App\Models\User $as = null): TestResponse
    {
        $as ??= $this->ceo;
        $query = http_build_query($q, '', '&', PHP_QUERY_RFC3986);
        $w = $this->actingAs($as)->get('/bookings/raw?' . $query);
        $b = $this->bot('GET', '/raw?' . $query, $as);
        $this->assertSame($w->status(), $b->status(), $b->getContent());
        if ($w->status() === 200) $this->assertSame(self::viewData($w), $b->json());

        return $b;
    }

    /** POST $in to the site's $what (fields, preview) as a form, then to the bot's as JSON: the same status and data. */
    private function samePost(string $what, array $in, ?\App\Models\User $as = null): TestResponse
    {
        $as ??= $this->ceo;
        $w = $this->actingAs($as)->post('/bookings/raw/' . $what, $in);
        $b = $this->bot('POST', '/raw/' . $what, $as, $in);
        $this->assertSame($w->status(), $b->status(), $b->getContent());
        if (in_array($w->status(), [200, 422], true)) $this->assertSame(self::viewData($w), $b->json());

        return $b;
    }

    public function test_raw_data_with_the_same_search_range_and_flags(): void
    {
        $this->three();
        $r = $this->sameScreen(['page' => self::PAGE])->assertOk()->json();
        $this->assertSame(['raw', 'Luna Dental'], [$r['tab'], $r['page']]);
        $this->assertSame(['2026-12-01', '2026-12-31', 3], [$r['data']['from'], $r['data']['to'], $r['data']['total']]);
        $this->assertSame(['Booking', 'Block', 'Booking'], array_map(fn ($row) => $row['values']['kind'], $r['data']['rows']));
        $this->assertSame('Marco Diaz', $r['data']['rows'][2]['values']['customer_name']);
        $this->assertSame('GCash', $r['data']['rows'][2]['values']['f:payment_method']);
        $this->assertArrayHasKey('flags', $r['data']['rows'][0]);

        $this->assertSame(1, $this->sameScreen(['page' => self::PAGE, 'q' => 'gcash'])->json('data.shown'));
        $this->assertSame(4, $this->sameScreen(['page' => self::PAGE, 'from' => '2026-12-01', 'to' => '2027-01-31'])->json('data.total'));
        $this->sameScreen(['page' => self::PAGE, 'from' => 'soon', 'to' => '2026-01-01']);
        $this->sameScreen([]); // no page: the first of the person's pages, as the screen

        // A record without a name is flagged the same way.
        $this->set($this->book(['date' => '2026-12-18', 'time' => '9:00 AM', 'psid' => '7004'])->id, ['customer_name' => '']);
        $flagged = $this->sameScreen(['page' => self::PAGE])->json('data');
        $this->assertSame(1, $flagged['flagged']);
    }

    public function test_calendar_fields_read_preview_save_and_reset(): void
    {
        $this->three();
        $f = $this->sameScreen(['page' => self::PAGE, 'tab' => 'fields'])->assertOk()->json();
        $this->assertSame('fields', $f['tab']);
        $this->assertTrue($f['canSave']);
        $this->assertSame('Marco Diaz', $f['sample']['record']['customer_name']);

        $p = $this->samePost('fields', self::MAP + ['page' => self::PAGE, 'action' => 'preview', 'card' => ['payment_method']])->assertOk()->json();
        $this->assertSame(['Preview only: nothing is saved yet.', true, ['payment_method']], [$p['notice'], $p['previewing'], $p['map']['card']]);
        $this->assertSame(0, $this->fieldRows()->count(), 'preview saves nothing');

        // Save through the API only (one write), then the screen reads it back the same.
        $s = $this->bot('POST', '/raw/fields', $this->ceo, ['action' => 'save', 'page' => self::PAGE, 'card' => ['preferred_branch']] + ['staff' => 'none'] + self::MAP)->assertOk()->json();
        $this->assertSame('Calendar fields saved.', $s['notice']);
        $this->assertSame(['preferred_branch'], Company::as('likha', fn () => app(CalendarFields::class)->of(self::PAGE))['card']);
        $this->assertSame('', Company::as('likha', fn () => app(CalendarFields::class)->of(self::PAGE))['staff']);
        $this->sameScreen(['page' => self::PAGE, 'tab' => 'fields']);

        $bad = $this->samePost('fields', ['action' => 'save', 'page' => self::PAGE, 'name' => 'none'] + self::MAP)->assertStatus(422)->json();
        $this->assertSame('Patient name must be mapped to a field.', $bad['errors445']['name'] ?? $bad['errors']['name'] ?? null);
        $this->samePost('fields', ['action' => 'save', 'page' => self::PAGE, 'card' => ['not_a_field']] + self::MAP)->assertStatus(422);

        $reset = $this->bot('POST', '/raw/fields', $this->ceo, ['action' => 'reset', 'page' => self::PAGE])->assertOk()->json();
        $this->assertSame('Calendar fields are back to the defaults.', $reset['notice']);
        $this->assertSame(0, $this->fieldRows()->where('active', true)->count());
    }

    public function test_only_the_ceo_and_the_owner_save_or_reset(): void
    {
        $this->three();
        $staff = $this->person('likha', 'Marketing');
        $this->navAllows('Marketing');
        $this->assertFalse($this->sameScreen(['page' => self::PAGE, 'tab' => 'fields'], $staff)->json('canSave'));
        $this->samePost('fields', self::MAP + ['page' => self::PAGE, 'action' => 'save'], $staff)->assertForbidden()->assertJsonPath('error', 'forbidden');
        $this->samePost('fields', ['page' => self::PAGE, 'action' => 'reset'], $staff)->assertForbidden();
        $this->samePost('fields', self::MAP + ['page' => self::PAGE, 'action' => 'preview'], $staff)->assertOk();
        $this->assertSame(0, $this->fieldRows()->count());

        $owner = $this->person('likha', 'Owner');
        $this->bot('POST', '/raw/fields', $owner, self::MAP + ['page' => self::PAGE, 'action' => 'save'])->assertOk();
        $this->assertGreaterThan(0, $this->fieldRows()->count());
    }

    public function test_preview_json_is_read_only_with_the_same_limits(): void
    {
        $this->three();
        $sample = json_encode([['booking_id' => 'B-101', 'patient_name' => 'Lorna Santos', 'appointment_date' => '2026-12-21', 'appointment_time' => '15:00', 'service' => 'Cleaning']]);
        $before = [DB::table('appointments')->count(), $this->fieldRows()->count()];
        $p = $this->samePost('preview', ['page' => self::PAGE, 'json' => $sample])->assertOk()->json();
        $this->assertSame('json', $p['tab']);
        $this->assertSame([], $p['preview']['errors']);
        $this->assertSame($sample, $p['pasted']);
        $broken = $this->samePost('preview', ['page' => self::PAGE, 'json' => '[{"booking_id": "B-1",'])->json('preview.errors');
        $this->assertContains('Broken JSON: Syntax error.', $broken);
        // The identity API takes the body as sent (no trimming, as every identity call): the same check, the text as pasted.
        $this->assertSame('[{"booking_id": "B-1", ', $this->bot('POST', '/raw/preview', $this->ceo, ['page' => self::PAGE, 'json' => '[{"booking_id": "B-1", '])
            ->assertOk()->assertJsonPath('preview.errors', $broken)->json('pasted'));
        $this->samePost('preview', ['page' => self::PAGE, 'json' => '<script>alert(1)</script>']);

        $big = $this->samePost('preview', ['page' => self::PAGE, 'json' => '[{"note": "' . str_repeat('a', 1048577) . '"}]'])->assertOk()->json('preview.errors');
        $this->assertStringContainsString('too big: 1 MB at most', implode(' ', $big));
        $many = $this->samePost('preview', ['page' => self::PAGE, 'json' => json_encode(array_fill(0, 2001, ['booking_id' => 'x']))])->assertOk()->json('preview.errors');
        $this->assertContains('Too many bookings: 2000 at most.', $many);
        $this->assertSame($before, [DB::table('appointments')->count(), $this->fieldRows()->count()], 'nothing written');

        // The body limit of this route only: room for the 1 MiB text, never more than its own cap.
        $this->api('POST', 'bookings/raw/preview', json_encode(['page' => self::PAGE, 'json' => str_repeat('a', SiteIdentityGuard::BOOKINGS_PREVIEW_BODY)]), $this->ceo)
            ->assertStatus(413)->assertJsonPath('error', 'too_large');
        $this->api('POST', 'bookings/blocks', json_encode(['page' => self::PAGE, 'reason' => str_repeat('a', SiteIdentityGuard::MAX_BODY)]), $this->ceo)
            ->assertStatus(413);
    }
}
