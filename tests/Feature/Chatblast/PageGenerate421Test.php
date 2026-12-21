<?php

namespace Tests\Feature\Chatblast;

use App\Services\Chatbot\PageGenerateAi;
use App\Services\PageSettings;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 421 phase 2: Generate on the page editor. The AI is a fake (no AI is called), the Image Host is faked over HTTP;
 * the result is Was / New per field and nothing is saved until the editor's Save.
 */
class PageGenerate421Test extends ChatblastTestCase
{
    private const PHOTO = 'https://botcake.pro/i/product-1.png';
    private const OUTSIDE_PHOTO = 'https://photos.example.com/p.png';

    /** @var array<int, array{page: string, system: string, user: string}> */
    public array $asked = [];
    public bool $aiFails = false;
    /** Amendment 421b-2: a call whose question has this text fails. */
    public string $failWhen = '';

    protected function setUp(): void
    {
        parent::setUp();
        // Spec 456: the page_settings source column (live since 2026-11-12): the last Generate is read from it.
        \Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => ['database/migrations/2026_11_12_100000_add_source_to_page_settings.php']]);
        Queue::fake();
        $this->page('Page Uno', '1001');
        $s = app(PageSettings::class);
        $s->set('Page Uno', 'chatbot', 'main_flow', 'Hi po {name}! Old main flow.');
        $s->set('Page Uno', 'chatbot', 'seq_1', 'Old follow-up one');
        $s->set('Page Uno', 'chatbot', 'seq_img_1', 'https://botcake.pro/i/old-step-1.png');
        $s->set('Page Uno', 'chatbot', 'seq_3', 'Old follow-up three');

        $test = $this;
        $this->app->instance(PageGenerateAi::class, new class($test) extends PageGenerateAi {
            public function __construct(private PageGenerate421Test $test)
            {
            }

            public function choice(string $page): array
            {
                return ['openai', 'gpt-4.1-mini'];
            }

            public function ask(string $page, string $system, string $user): array
            {
                $this->test->asked[] = compact('page', 'system', 'user');
                $base = ['provider' => 'openai', 'model' => 'gpt-4.1-mini', 'tokens_in' => 3000, 'tokens_out' => 5000];
                if ($this->test->aiFails || ($this->test->failWhen !== '' && str_contains($user, $this->test->failWhen))) return $base + ['ok' => false, 'error' => 'OpenAI has no credit on this key.'];
                [$texts, $pics] = array_pad(explode("Pictures to word:", $user), 2, '');
                preg_match_all('/^- ([a-z0-9_]+):/m', $texts, $t);
                preg_match_all('/^- ([a-z0-9_]+):/m', $pics, $p);

                return $base + ['ok' => true, 'answer' => [
                    'texts' => array_combine($t[1], array_map(fn ($k) => 'New ' . $k . ' for {name}', $t[1])),
                    'images' => array_combine($p[1], array_map(fn ($k) => ['title' => 'Title ' . $k, 'sub' => 'Sub ' . $k], $p[1])),
                ]];
            }
        });
        Http::swap(new Factory());
        Http::preventStrayRequests();
        $n = 0;
        Http::fake([
            self::PHOTO => Http::response($this->png(), 200, ['Content-Type' => 'image/png']),
            'https://botcake.pro/api/v1/images' => function () use (&$n) {
                $n++;

                return Http::response(['id' => $n, 'url' => 'https://botcake.pro/i/gen-' . $n . '.png', 'folder' => ['id' => 3, 'name' => '1001'],
                    'width' => 1080, 'height' => 1080, 'bytes' => 1000], 201);
            },
        ]);
        config(['services.image_host.key' => 'ih_test_key']);
    }

    private function png(): string
    {
        $im = imagecreatetruecolor(300, 200);
        imagefill($im, 0, 0, imagecolorallocate($im, 200, 120, 40));
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    private function form(array $over = []): array
    {
        // Spec 456: the form has a price mode (Current Setup here) instead of the price options.
        $f = $over + [
            'product_name' => 'Collagen Coffee', 'price_mode' => 'current', 'current' => ['per_piece' => '499', 'min_qty' => '1', 'shipping_fee' => '80', 'offer' => '1 BOX PROMO'],
            'item_name' => 'COLLAGEN COFFEE', 'product_photos' => [self::PHOTO, self::OUTSIDE_PHOTO],
            'selling_points' => "Sugar-free\nWith collagen", 'who_buys' => 'Women 30+', 'language' => 'Taglish',
        ];
        // Amendment 456-4: the test company has no house defaults; it types the house wording as its own rules.
        $f['vars'] = ($f['vars'] ?? []) + \App\Services\Chatbot\GenerateOffer::houseDefaults();

        return $f;
    }

    private function generated(array $body): array
    {
        $token = $this->postJson('/chatbot/pages-api/generate', $body + ['page' => '1001'])->assertOk()->json('token');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{32}$/', $token);

        return $this->getJson('/chatbot/pages-api/generate-status?token=' . $token)->assertOk()->json();
    }

    private function byKey(array $result): array
    {
        return collect($result['fields'])->keyBy('key')->all();
    }

    public function test_generate_writes_every_text_and_picture_as_was_and_new_and_saves_nothing(): void
    {
        $this->actingAs($this->user());
        // Spec 456: the Main Flow picture and follow-up 1's are photos picked on the form; follow-up 3 has none.
        $r = $this->generated(['form' => $this->form(['images' => ['picture' => '0', 'seq_1' => '1', 'seq_3' => '']])]);

        $this->assertSame('done', $r['state']);
        $f = $this->byKey($r);
        // Texts the AI writes: after order 1-4 and the comments.
        foreach (['after_order_1', 'after_order_4', 'comment_reply_1', 'comment_pm'] as $k) {
            $this->assertSame('New ' . $k . ' for {name}', $f[$k]['new'], $k);
            $this->assertSame('text', $f[$k]['kind']);
        }
        // Spec 456: the messages, forms, follow-ups the page uses (up to step 3) and the Loop prompts are the house
        // templates (PageGenerate456Test).
        foreach (['main_flow', 'main_flow_2', 'fill_up_form', 'loop_3_form', 'seq_1', 'seq_2', 'seq_3', 'prompt_1', 'prompt_3'] as $k) {
            $this->assertNull($f[$k]['error'], $k);
            $this->assertSame('text', $f[$k]['kind']);
            $this->assertStringNotContainsString('New ' . $k, $f[$k]['new'], $k);
        }
        $this->assertStringContainsString('PANALONG-PANALO KA SA PROMO NA ’TO!', $f['main_flow']['new']);
        $this->assertStringStartsWith('✅ Order Confirmed!', $f['loop_3_form']['new']);
        $this->assertStringContainsString('Collagen Coffee', $f['prompt_1']['new']);
        $this->assertArrayNotHasKey('seq_4', $f);
        $this->assertSame('Hi po {name}! Old main flow.', $f['main_flow']['was']);
        $this->assertSame('messages', $f['main_flow']['group']);
        $this->assertSame('followups', $f['seq_2']['group']);
        // The product as typed.
        $this->assertSame('Collagen Coffee', $f['product_name']['new']);
        // Spec 456: one amount, what the customer pays in all (₱499 + ₱80), in the shape SHOP DETAILS reads.
        $this->assertSame('₱579 - 1 BOX PROMO', $f['price']['new']);
        $this->assertSame('1', $f['quantity']['new']);
        $this->assertSame("Sugar-free\nWith collagen", $f['selling_points']['new']);
        // Pictures: the picked photos as they are; after order ones made here and uploaded into the page's folder.
        $this->assertSame(self::PHOTO, $f['picture']['new']);
        $this->assertSame(self::OUTSIDE_PHOTO, $f['seq_img_1']['new']);
        $this->assertSame('https://botcake.pro/i/old-step-1.png', $f['seq_img_1']['was']);
        $this->assertArrayNotHasKey('seq_img_3', $f, 'none picked: no picture');
        foreach (['after_order_img_1', 'after_order_img_2'] as $k) {
            $this->assertSame('image', $f[$k]['kind'], $k);
            $this->assertNull($f[$k]['error'], $k);
            $this->assertMatchesRegularExpression('#^https://botcake\.pro/i/gen-\d+\.png$#', $f[$k]['new']);
        }
        $uploads = Http::recorded(fn ($req) => $req->url() === 'https://botcake.pro/api/v1/images');
        $this->assertCount(4, $uploads); // 4 after order
        foreach ($uploads as [$req]) {
            $this->assertTrue($req->hasHeader('Authorization', 'Bearer ih_test_key'));
            $this->assertTrue(collect($req->data())->contains(fn ($p) => ($p['name'] ?? '') === 'folder' && ($p['contents'] ?? '') === '1001'));
            $file = collect($req->data())->firstWhere('name', 'file');
            $this->assertSame([1080, 1080], array_slice(getimagesizefromstring($file['contents']), 0, 2));
        }
        // The photo on the Image Host was read; a photo on any other address never is.
        Http::assertSent(fn ($req) => $req->url() === self::PHOTO);
        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'photos.example.com'));
        // The cost of the run, from the model's price.
        $this->assertSame('gpt-4.1-mini', $r['cost']['model']);
        $this->assertSame(6000, $r['cost']['tokens_in']); // spec 456: two calls (the fields, the slots of the house messages)
        $this->assertGreaterThan(0, $r['cost']['usd']);
        // One question, in the company's language choice, with the product facts (spec 456: then the slots).
        $this->assertCount(2, $this->asked);
        $this->assertStringContainsString('Taglish', $this->asked[0]['system']);
        $this->assertStringContainsString('Price: ₱579 for 1 PC (COD, shipping included)', $this->asked[0]['user']);
        // Nothing saved: the editor's draft takes what is picked, Save keeps it.
        $s = app(PageSettings::class);
        $this->assertSame('Hi po {name}! Old main flow.', $s->get('Page Uno', 'chatbot', 'main_flow'));
        $this->assertNull($s->get('Page Uno', 'chatbot', 'seq_2'));
        $this->assertNull($s->get('Page Uno', 'chatbot', 'product_name'));
    }

    public function test_without_an_image_host_key_the_texts_are_still_written_and_the_pictures_say_why(): void
    {
        config(['services.image_host.key' => null]);
        $this->actingAs($this->user());
        $r = $this->generated(['form' => $this->form()]);

        $this->assertSame('done', $r['state']);
        $f = $this->byKey($r);
        $this->assertSame('New comment_pm for {name}', $f['comment_pm']['new']);
        $this->assertStringContainsString('PANALONG-PANALO', $f['main_flow']['new']);
        // Spec 456: the made pictures (after order) say why; the Main Flow and follow-up pictures are picked photos.
        $this->assertSame('Not uploaded: Image Host key missing', $f['after_order_img_1']['error']);
        $this->assertSame('', $f['after_order_img_1']['new']);
        $this->assertArrayNotHasKey('picture', $f);
        Http::assertNotSent(fn ($req) => str_contains($req->url(), '/api/v1/images'));
        // The estimate says so before it runs.
        $e = $this->postJson('/chatbot/pages-api/generate-estimate', ['page' => '1001', 'form' => $this->form()])->assertOk()->json();
        $this->assertFalse($e['image_host']);
        $this->assertSame('gpt-4.1-mini', $e['model']);
        $this->assertGreaterThan(0, $e['usd']);
        $this->assertSame(8, $e['images']);
    }

    public function test_regenerate_writes_only_the_fields_asked(): void
    {
        $this->actingAs($this->user());
        $r = $this->generated(['form' => $this->form(), 'only' => ['seq_2']]);

        $this->assertSame(['seq_2'], array_keys($this->byKey($r)));
        $this->assertStringContainsString('- seq_2:', $this->asked[0]['user']);
        $this->assertStringNotContainsString('- main_flow:', $this->asked[0]['user']);
        Http::assertNotSent(fn ($req) => str_contains($req->url(), '/api/v1/images'));
        // A picture alone: no text asked of the AI beyond its words, one upload.
        $r = $this->generated(['form' => $this->form(), 'only' => ['after_order_img_3']]);
        $this->assertSame(['after_order_img_3'], array_keys($this->byKey($r)));
        $this->assertCount(1, Http::recorded(fn ($req) => str_contains($req->url(), '/api/v1/images')));
        // Spec 456: a follow-up's picture alone is its picked photo: no AI, no upload.
        $asked = count($this->asked);
        $r = $this->generated(['form' => $this->form(['images' => ['seq_3' => '0']]), 'only' => ['seq_img_3']]);
        $this->assertSame([self::PHOTO], array_column($r['fields'], 'new'));
        $this->assertCount($asked, $this->asked);
        $this->assertCount(1, Http::recorded(fn ($req) => str_contains($req->url(), '/api/v1/images')));
        // A field Generate does not write, or a system key, is refused.
        $this->postJson('/chatbot/pages-api/generate', ['page' => '1001', 'form' => $this->form(), 'only' => ['restricted_until']])->assertStatus(422);
        $this->postJson('/chatbot/pages-api/generate', ['page' => '1001', 'form' => $this->form(), 'only' => []])->assertStatus(422);
    }

    public function test_the_form_is_checked_the_result_is_for_its_owner_only_and_an_ai_failure_is_said(): void
    {
        $this->actingAs($this->user());
        $this->postJson('/chatbot/pages-api/generate', ['page' => '1001', 'form' => $this->form(['product_name' => ''])])
            ->assertStatus(422)->assertJsonPath('errors.product_name', 'Type the product name.');
        // Spec 456: the price of the price mode (was: a price option without its price).
        $this->postJson('/chatbot/pages-api/generate', ['page' => '1001', 'form' => $this->form(['current' => ['per_piece' => '', 'min_qty' => '1', 'shipping_fee' => '80']])])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['per_piece']]);
        $this->postJson('/chatbot/pages-api/generate', ['page' => '9999', 'form' => $this->form()])->assertNotFound();
        $this->getJson('/chatbot/pages-api/generate')->assertStatus(405);
        $this->assertSame([], $this->asked);

        $token = $this->postJson('/chatbot/pages-api/generate', ['page' => '1001', 'form' => $this->form()])->json('token');
        $this->getJson('/chatbot/pages-api/generate-status?token=' . $token)->assertOk();
        // Someone else (same company) cannot read it; a made-up token is gone.
        $this->actingAs($this->user('CEO', 'other-ceo@example.test'));
        $this->getJson('/chatbot/pages-api/generate-status?token=' . $token)->assertNotFound();
        $this->getJson('/chatbot/pages-api/generate-status?token=' . str_repeat('a', 32))->assertNotFound();

        $this->aiFails = true;
        $uploads = count(Http::recorded(fn ($req) => str_contains($req->url(), '/api/v1/images')));
        $r = $this->generated(['form' => $this->form()]);
        $this->assertSame('failed', $r['state']);
        $this->assertSame('OpenAI has no credit on this key.', $r['error']);
        $this->assertCount($uploads, Http::recorded(fn ($req) => str_contains($req->url(), '/api/v1/images')));

        // Turned off: refused, and the editor shows no Generate.
        config(['services.chatbot.generate' => false]);
        $this->postJson('/chatbot/pages-api/generate', ['page' => '1001', 'form' => $this->form()])->assertForbidden();
        $this->get('/chatbot/pages/1001')->assertOk()->assertSee('data-generate="0"', false);
        // The API says so too (the bot's screens read it there).
        $this->getJson('/chatbot/pages-api/page?page=1001')->assertOk()->assertJsonPath('generate', false);
        $this->getJson('/chatbot/pages-api/list')->assertOk()->assertJsonPath('generate', false);
        config(['services.chatbot.generate' => true]);
        $this->get('/chatbot/pages/1001')->assertOk()->assertSee('data-generate="1"', false)->assertSee('chatbot-page-generate.js', false);
    }

    /**
     * Amendment 421-4 item 9: a product photo over 24 million pixels or 10 MB is never decoded (the size is read from
     * its header first), and a run that dies without an answer is said as failed, not left "running".
     */
    public function test_421_4_9_a_huge_photo_is_never_decoded_and_a_dead_run_is_failed(): void
    {
        $header = fn (int $w, int $h) => "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NN', $w, $h)."\x08\x06\x00\x00\x00".pack('N', 0);
        $this->assertFalse(\App\Services\Chatbot\PageImages::decodable($header(6000, 5000)), '30 million pixels');
        $this->assertFalse(\App\Services\Chatbot\PageImages::decodable($header(1000, 1000).str_repeat("\0", 10 * 1024 * 1024)), 'over 10 MB');
        $this->assertTrue(\App\Services\Chatbot\PageImages::decodable($header(4000, 6000)), '24 million pixels');
        $this->assertFalse(\App\Services\Chatbot\PageImages::decodable('not a picture'));

        // A run whose process died (no answer written) is failed once it is past the run's time limit.
        $this->actingAs($ceo = $this->user());
        $gen = app(\App\Services\Chatbot\PageGenerate::class);
        $key = (new \ReflectionMethod(\App\Services\Chatbot\PageGenerate::class, 'key'))->invoke(null, \App\Support\Company::current(), str_repeat('d', 32));
        \Illuminate\Support\Facades\Cache::put($key, ['state' => 'running', 'page' => 'Page Uno', 'user' => $ceo->id, 'at' => now()->subSeconds(\App\Services\Chatbot\PageGenerate::RUN_SECONDS + 5)->toIso8601String()], 600);
        $this->assertSame('failed', $gen->status(str_repeat('d', 32))['state']);
        \Illuminate\Support\Facades\Cache::put($key, ['state' => 'running', 'page' => 'Page Uno', 'user' => $ceo->id, 'at' => now()->subSeconds(30)->toIso8601String()], 600);
        $this->assertSame('running', $gen->status(str_repeat('d', 32))['state']);
    }
    /** Spec 421b amendment 1 C: the company's own fields are written by the same AI call; picture-like ones get a picture. */
    public function test_421b_c_generate_fills_the_companys_own_fields_too(): void
    {
        $this->actingAs($this->user());
        $fields = app(\App\Services\ChatbotFields::class);
        $fields->add('Supplier Note');
        $fields->add('Bundle Offer Text');
        $fields->add('Promo Pic');
        $s = app(PageSettings::class);
        // A system key in use is never written.
        $s->set('Page Uno', 'chatbot', 'restricted_until', '2026-12-31', false, null, true);

        $this->asked = [];
        $r = $this->generated(['form' => $this->form()]);
        $this->assertSame('done', $r['state']);
        $f = $this->byKey($r);
        // Amendment 421b-2: the built-in fields in call 1, the company's own in a call after them (spec 456: the slots of
        // the house messages second).
        $this->assertCount(3, $this->asked);
        $this->assertStringNotContainsString('own field', $this->asked[0]['user']);
        $this->assertStringContainsString('- comment_pm:', $this->asked[0]['user']);
        $this->assertStringContainsString('- main_flow:', $this->asked[1]['user']);
        $this->assertStringNotContainsString('- main_flow:', $this->asked[2]['user']);
        // The AI is told each custom field by its name.
        $this->assertStringContainsString('- supplier_note: the page\'s own field "Supplier Note"', $this->asked[2]['user']);
        $this->assertStringContainsString('- bundle_offer_text: the page\'s own field "Bundle Offer Text"', $this->asked[2]['user']);
        foreach (['supplier_note', 'bundle_offer_text'] as $k) {
            $this->assertSame('New ' . $k . ' for {name}', $f[$k]['new'], $k);
            $this->assertSame('text', $f[$k]['kind']);
            $this->assertArrayHasKey('was', $f[$k]);
        }
        // "Promo Pic" is a picture: a template picture uploaded like the built-in ones.
        $this->assertSame('image', $f['promo_pic']['kind']);
        $this->assertMatchesRegularExpression('#^https://botcake.pro/i/gen-\d+\.png$#', $f['promo_pic']['new']);
        $this->assertArrayNotHasKey('restricted_until', $f);
        // (The Generate inputs come back from the form as before; system keys never.)
        foreach (['flow_id', 'active', 'restricted_by'] as $never) $this->assertArrayNotHasKey($never, $f, $never);
        // A custom field whose value is a picture link is a picture too, whatever its name.
        $fields->add('Banner');
        $s->set('Page Uno', 'chatbot', 'banner', 'https://botcake.pro/i/banner.jpg');
        $f = $this->byKey($this->generated(['form' => $this->form(), 'only' => ['banner', 'supplier_note']]));
        $this->assertEqualsCanonicalizing(['banner', 'supplier_note'], array_keys($f));
        $this->assertSame('image', $f['banner']['kind']);
        $this->assertSame('text', $f['supplier_note']['kind']);
    }

    /** Amendment 421b-2: the company's own fields go in calls of at most 15 after call 1; the cost is summed. */
    public function test_421b_2_own_fields_go_in_calls_of_15_after_the_built_in_call_and_the_cost_is_summed(): void
    {
        $this->actingAs($this->user());
        $fields = app(\App\Services\ChatbotFields::class);
        foreach (range(1, 17) as $i) $fields->add('Own Note ' . $i);

        $r = $this->generated(['form' => $this->form()]);
        $this->assertSame('done', $r['state']);
        // Spec 456: and the slots call second (was: the prompts' guide call last).
        $this->assertCount(4, $this->asked);
        $count = fn (int $i) => preg_match_all('/^- own_note_\d+:/m', $this->asked[$i]['user']);
        $this->assertSame([0, 0, 15, 2], [$count(0), $count(1), $count(2), $count(3)]);
        $this->assertSame(12000, $r['cost']['tokens_in']);
        $this->assertSame(20000, $r['cost']['tokens_out']);
        $f = $this->byKey($r);
        $this->assertSame('New own_note_17 for {name}', $f['own_note_17']['new']);
        $this->assertSame('New comment_pm for {name}', $f['comment_pm']['new']);
    }

    /** Amendment 421b-2: a failed own-field call marks only its own fields; everything else still comes back. */
    public function test_421b_2_a_failed_own_field_call_marks_only_its_fields(): void
    {
        $this->actingAs($this->user());
        $fields = app(\App\Services\ChatbotFields::class);
        foreach (range(1, 16) as $i) $fields->add('Own Note ' . $i);
        $this->failWhen = '- own_note_16:';

        $r = $this->generated(['form' => $this->form()]);
        $this->assertSame('done', $r['state']);
        $f = $this->byKey($r);
        $this->assertSame('OpenAI has no credit on this key.', $f['own_note_16']['error']);
        $this->assertSame('', $f['own_note_16']['new']);
        $this->assertNull($f['own_note_15']['error']);
        $this->assertSame('New own_note_15 for {name}', $f['own_note_15']['new']);
        $this->assertSame('New comment_pm for {name}', $f['comment_pm']['new']);
        $this->assertNull($f['seq_1']['error']);
    }

    /** Amendment 421b-2: an own field that has a value comes unticked; an empty one ticked; the same for own pictures. */
    public function test_421b_2_own_fields_with_a_value_come_unticked(): void
    {
        $this->actingAs($me = $this->user());
        $fields = app(\App\Services\ChatbotFields::class);
        $fields->add('Supplier Note');
        $fields->add('Bundle Offer Text');
        $fields->add('Promo Pic');
        $fields->add('Banner Photo');
        $s = app(PageSettings::class);
        // Spec 456 with amendment 456-4: a value Generate never wrote is the team's own; one it wrote is hand once a person edits it.
        $s->set('Page Uno', 'chatbot', 'comment_pm', 'From an earlier Generate', false, $me->id, false, \App\Services\Chatbot\PageGenerate::SOURCE);
        $s->set('Page Uno', 'chatbot', 'supplier_note', 'Kept by the team', false, $me->id);
        $s->set('Page Uno', 'chatbot', 'promo_pic', 'https://botcake.pro/i/promo.png', false, $me->id);
        $s->set('Page Uno', 'chatbot', 'seq_2', 'Typed again by hand', false, $me->id);

        $f = $this->byKey($this->generated(['form' => $this->form()]));
        $this->assertFalse($f['supplier_note']['ticked']);
        $this->assertTrue($f['bundle_offer_text']['ticked']);
        $this->assertFalse($f['promo_pic']['ticked']);
        $this->assertTrue($f['banner_photo']['ticked']);
        // Spec 450: a built-in field written by hand comes unticked too.
        $this->assertFalse($f['seq_2']['ticked']);
        $this->assertSame('Typed again by hand', $f['seq_2']['was']);
        // Amendment 456-4 (as 421b-2): a value Generate never wrote (setUp's) is the team's own: unticked, left by Select all.
        $this->assertFalse($f['seq_1']['ticked']);
        $this->assertTrue($f['seq_1']['keep']);
        // A value Generate wrote that nobody edited since comes ticked.
        $this->assertTrue($f['comment_pm']['ticked']);
        $this->assertSame('Old follow-up one', $f['seq_1']['was']);
    }
}
