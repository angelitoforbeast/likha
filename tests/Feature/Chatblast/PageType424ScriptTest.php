<?php

namespace Tests\Feature\Chatblast;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Spec 424, the browser side in node (tests/js/call-global.cjs): Generate's form by the page's type (an Appointments
 * page asks for the business, its services filled from the booking setup) and the list's Type filter in the address.
 * Without node: skipped.
 */
class PageType424ScriptTest extends TestCase
{
    private static ?bool $node = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (self::$node === null) {
            try {
                $probe = new Process(['node', '--version']);
                $probe->run();
                self::$node = $probe->isSuccessful();
            } catch (\Throwable $e) {
                self::$node = false;
            }
        }
        if (!self::$node) $this->markTestSkipped('skipped: node not found');
    }

    private function call(string $name, array $scripts, string $fn, mixed ...$args): mixed
    {
        $root = dirname(__DIR__, 3);
        $process = new Process(['node', $root . '/tests/js/call-global.cjs', $name, ...array_map(fn ($s) => $root . '/public/js/' . $s, $scripts)]);
        $process->setInput(json_encode([['fn' => $fn, 'args' => $args]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'node: ' . trim($process->getErrorOutput()));
        $out = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR)[0];
        $this->assertArrayNotHasKey('error', $out, $fn . ': ' . ($out['error'] ?? ''));

        return $out['value'];
    }

    public function test_424_generate_asks_an_appointments_page_for_its_business_with_the_booking_services(): void
    {
        $scripts = ['chatbot-pages-ui.js', 'chatbot-page-generate.js'];
        $values = ['$fn' => 'function (k) { return {gen_business_name: "Glow Spa", selling_points: "Licensed", product_name: "Kape"}[k] || ""; }'];
        $page = ['page_type' => 'appointments', 'booking_services' => [['name' => 'Facial', 'minutes' => 60, 'price' => '1200'], ['name' => 'Consult', 'minutes' => 15, 'price' => '']]];
        $form = $this->call('CbGenerate', $scripts, 'formFrom', $values, $page);
        $this->assertTrue($form['appointments']);
        $this->assertSame('Glow Spa', $form['business_name']);
        $this->assertSame("Facial - 60 min - 1200\nConsult - 15 min", $form['services']);
        $this->assertSame('Licensed', $form['selling_points']);
        $this->assertArrayNotHasKey('prices', $form);

        // The page's own services field wins over the booking setup.
        $own = ['$fn' => 'function (k) { return {gen_business_services: "Massage - 90 min - 1500"}[k] || ""; }'];
        $this->assertSame('Massage - 90 min - 1500', $this->call('CbGenerate', $scripts, 'formFrom', $own, $page)['services']);

        // An Orders page (and a page without a type): the product form, as before.
        $orders = $this->call('CbGenerate', $scripts, 'formFrom', $values, ['page_type' => 'orders']);
        $this->assertSame('Kape', $orders['product_name']);
        $this->assertArrayNotHasKey('appointments', $orders);
        $this->assertSame('Kape', $this->call('CbGenerate', $scripts, 'formFrom', $values)['product_name']);
    }

    public function test_424_the_type_filter_goes_in_the_address_and_back(): void
    {
        $query = $this->call('CbUi', ['chatbot-pages-ui.js'], 'filterQuery', ['page_type' => 'appointments', 'active' => 'on']);
        $this->assertStringContainsString('f_page_type=appointments', $query);
        $this->assertSame(['active' => 'on', 'page_type' => 'appointments'], $this->call('CbUi', ['chatbot-pages-ui.js'], 'filterRead', '?' . $query));
    }
}