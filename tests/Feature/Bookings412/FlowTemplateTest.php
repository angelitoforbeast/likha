<?php

namespace Tests\Feature\Bookings412;

use App\Models\ChatbotFlow;
use App\Services\Bookings\BookingFlow;
use App\Services\Bookings\BookingSteps;
use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\FlowGraph;
use App\Support\Company;

/**
 * Spec 412 "Booking flow template", amendment 412-3 (c): "Create booking flow" makes a flow from the booking steps of the
 * flow editor (Booking: open times, Booking: book) with the existing AI, Send message and Condition steps; no API source
 * and no key. Never over a page's flow.
 */
class FlowTemplateTest extends BookingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPage();
    }

    public function test_create_booking_flow_links_a_published_flow_and_never_replaces_one(): void
    {
        $flow = Company::as('likha', fn () => app(BookingFlow::class)->create('likha', self::PAGE, null));
        $this->assertNotNull($flow->published_at);
        $this->assertSame('Booking – Luna Dental', $flow->name);
        $this->assertSame($flow->id, app(BookingFlow::class)->pageFlow(self::PAGE)?->id, 'linked to the page');
        Company::as('likha', function () use ($flow) {
            $this->assertSame($flow->graph, FlowGraph::clean($flow->graph), 'a valid graph');
            $this->assertNull(FlowGraph::publishProblems($flow->graph));
        });
        $types = array_unique(array_column($flow->graph['nodes'], 'type'));
        sort($types);
        $this->assertSame(['ai', 'booking_book', 'booking_open_times', 'condition', 'send', 'start'], $types, 'the booking steps, no table step');
        $this->assertStringNotContainsString('/api/bookings', json_encode($flow->graph), 'no API');
        $this->assertStringContainsString('Cleaning, Filling', json_encode($flow->graph), 'the page\'s services in the instructions');
        $this->assertStringContainsString('Dr. Sofia Reyes, Dr. Carlo Lim', json_encode($flow->graph), 'and its staff');

        // Amendment 412-2: the customer fields the flow saves, and the booking takes them.
        $saved = array_values(array_filter(array_map(fn ($n) => $n['config']['save_to'] ?? null, $flow->graph['nodes'])));
        foreach (['booking_date', 'booking_service', 'booking_staff', 'customer_phone', 'booking_time', 'booking_preferred_branch', 'booking_payment_method'] as $f) {
            $this->assertContains(\App\Services\Chatbot\ChatbotVars::norm($f), $saved, 'saved as the editor names it');
        }
        $byId = array_column($flow->graph['nodes'], null, 'id');
        $book = collect($flow->graph['nodes'])->firstWhere('type', 'booking_book');
        $this->assertSame(array_keys(BookingSteps::INPUTS['booking_book']), array_keys($book['config']['inputs']), 'every input');
        $this->assertSame('{{booking_time}}', $book['config']['inputs']['time']);
        $this->assertSame([['key' => 'preferred_branch', 'value' => '{{booking_preferred_branch}}'], ['key' => 'payment_method', 'value' => '{{booking_payment_method}}']], $book['config']['fields']);
        $this->assertSame('booking id', $book['config']['outputs']['id'], 'the booking number is saved');
        $open = collect($flow->graph['nodes'])->firstWhere('type', 'booking_open_times');
        $this->assertSame('booking times', $open['config']['outputs']['times']);

        // The exits: open -> offer, none -> "no open times", booked -> done, taken -> open times again, failed -> sorry.
        $from = fn (string $id, string $port) => $byId[collect($flow->graph['edges'])->first(fn ($e) => $e['from'] === $id && $e['port'] === $port)['to']] ?? null;
        $this->assertSame('ai', $from($open['id'], 'open')['type']);
        $this->assertStringContainsString('walang bakanteng oras', $from($open['id'], 'none')['config']['items'][0]['value']);
        $this->assertStringContainsString('Booked na po kayo', $from($book['id'], 'booked')['config']['items'][0]['value']);
        $this->assertSame('booking_open_times', $from($book['id'], 'taken')['type']);
        $this->assertStringContainsString('{{booking_error}}', $from($book['id'], 'failed')['config']['items'][0]['value']);

        // Filling's fields are asked only for Filling.
        $ask = collect($flow->graph['nodes'])->first(fn ($n) => ($n['config']['save_to'] ?? '') === 'booking preferred branch');
        $into = collect($flow->graph['edges'])->where('to', $ask['id'])->all();
        $this->assertCount(1, $into);
        $cond = $byId[array_values($into)[0]['from']];
        $this->assertSame('condition', $cond['type']);
        $this->assertSame([['variable' => 'booking_service', 'rule' => 'is', 'value' => 'Filling']], $cond['config']['rows']);

        try {
            Company::as('likha', fn () => app(BookingFlow::class)->create('likha', self::PAGE, null));
            $this->fail('the page has a flow');
        } catch (\App\Services\Bookings\BookingError $e) {
            $this->assertSame('invalid', $e->errorCode);
        }
        $this->assertSame(1, ChatbotFlow::count());

        // A page whose flow is another one keeps it.
        $this->fbPage('Sol Spa', '5002');
        $mine = ChatbotFlow::create(['name' => 'My own flow', 'graph' => ['nodes' => [['id' => 'n1', 'type' => 'start', 'x' => 0, 'y' => 0, 'config' => []]], 'edges' => []]]);
        app(ChatbotPage::class)->link('Sol Spa', $mine, null);
        $this->expectException(\App\Services\Bookings\BookingError::class);
        try {
            Company::as('likha', fn () => app(BookingFlow::class)->create('likha', 'Sol Spa', null));
        } finally {
            $this->assertSame($mine->id, app(BookingFlow::class)->pageFlow('Sol Spa')->id);
        }
    }

    public function test_the_setup_buttons_are_for_the_ceo_and_owner_of_an_appointments_company(): void
    {
        $this->allowIp('likha', '127.0.0.1');
        $ceo = $this->person('likha', 'CEO');
        $staff = $this->person('likha', 'Marketing');

        // Amendment 412-3 (a): staff use the calendar by default, but the setup stays the CEO's and the Owner's.
        $this->actingAs($staff)->postJson('/bookings/setup/flow', ['page' => self::PAGE])->assertStatus(403);
        // Amendment 412-3 (c): no booking key and no API sources any more.
        $this->actingAs($ceo)->postJson('/bookings/setup/sources')->assertNotFound();
        $this->actingAs($ceo)->postJson('/bookings/setup/api-key')->assertNotFound();
        $this->postJson('/api/bookings/flow/book', [])->assertNotFound();
        $this->getJson('/api/bookings/flow/open-times?q=x')->assertNotFound();
        $html = $this->actingAs($ceo)->get('/bookings/setup?page=Luna%20Dental')->assertOk()->getContent();
        $this->assertStringContainsString('Booking: open times', $html);
        $this->assertStringNotContainsString('booking key', strtolower($html));

        $this->actingAs($ceo)->postJson('/bookings/setup/flow', ['page' => self::PAGE])->assertStatus(201)->assertJsonPath('flow.name', 'Booking – Luna Dental');

        \App\Support\BusinessType::set('likha', 'orders');
        $this->actingAs($ceo)->postJson('/bookings/setup/flow', ['page' => 'Sol Spa'])->assertStatus(404);
    }
}
