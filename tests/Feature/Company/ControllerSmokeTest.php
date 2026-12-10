<?php

namespace Tests\Feature\Company;

use App\Http\Middleware\AllowedIpMiddleware;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Amendment 368-1, done when 1: one route of every controller spec 368 changed answers without a server error, signed
 * in as the CEO on a database built from every migration that runs on sqlite (the MySQL-only data fixes are skipped).
 * No request leaves the test: every outside call is faked.
 */
class ControllerSmokeTest extends TestCase
{
    /** The controllers changed since 0dedd97c (git diff --name-only 0dedd97c -- app/Http/Controllers). */
    private const CHANGED = [
        'AdAccountController', 'AdsManagerCampaignsController', 'CancelDetectorImportController', 'ChatbotController',
        'ChatbotFailoverController', 'ChatbotFlowController', 'ChatbotOwnersController', 'ConversationTrackerImportController',
        'Encoder\\Checker1SettingsController', 'FacebookAdsController', 'FeeSettingController', 'FinanceController',
        'GatewaySiteController', 'ItemController', 'ItemHoldSnapshotController', 'ItemTypeMappingController',
        'JntCheckerController', 'JntRemittanceController', 'JntShipmentController', 'JntSupplyController',
        'JntUploadV2Controller', 'JntV2PipelineController', 'JntWaybillPrintController', 'LikhaOrderImportController',
        'MacroCheckerController', 'MacroGsheetController', 'MacroOutputController', 'OfflineAdController',
        'OwnerColumnSettingsController', 'OwnerPrivateController', 'PageSenderMappingController', 'PageSettingController',
        'PaymentActivityController', 'PhoneWhitelistController', 'QueueManagerController', 'SummaryOverallController',
        'SupplyFinanceController', 'ValidationListController',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $migrator = app('migrator');
        if (!$migrator->repositoryExists()) $migrator->getRepository()->createRepository();
        foreach (glob(base_path('database/migrations/*.php')) as $file) {
            try {
                $migrator->run([$file]);
            } catch (\Throwable) {
                // MySQL-only statements (data fixes, MODIFY, information_schema): not needed for a smoke request.
            }
        }
        Http::preventStrayRequests();
        Http::fake();
        Bus::fake();
        Queue::fake();
        $this->withoutMiddleware(AllowedIpMiddleware::class);
        config(['app.debug' => true]); // the error message in a failure
    }

    /** The route to use where the first one cannot answer on sqlite (MySQL-only SQL in the page, unchanged by 368). */
    private const ROUTE = ['QueueManagerController' => 'queue-manager/history/data'];

    /** Controllers without a working route before 368 (unchanged): only the class is checked. */
    private const NO_ROUTE = [
        'FacebookAdsController' => 'its only route names a method fetch() that does not exist (already so at 0dedd97c)',
        'PhoneWhitelistController' => 'no route uses it (already so at 0dedd97c)',
    ];

    public static function controllers(): array
    {
        $out = [];
        foreach (self::CHANGED as $c) $out[$c] = [$c];

        return $out;
    }

    /** One route of the controller: a GET without parameters first, else a GET, else the first route. */
    private function routeOf(string $class): ?\Illuminate\Routing\Route
    {
        $mine = array_values(array_filter(Route::getRoutes()->getRoutes(),
            fn ($r) => ltrim((string) $r->getControllerClass(), '\\') === $class && method_exists($class, $r->getActionMethod())));
        $short = substr($class, strlen('App\\Http\\Controllers\\'));
        if (isset(self::ROUTE[$short])) $mine = array_values(array_filter($mine, fn ($r) => $r->uri() === self::ROUTE[$short]));
        usort($mine, fn ($a, $b) => [!in_array('GET', $a->methods(), true), $a->parameterNames() !== []] <=> [!in_array('GET', $b->methods(), true), $b->parameterNames() !== []]);

        return $mine[0] ?? null;
    }

    #[DataProvider('controllers')]
    public function test_S_368_1_a_route_of_each_changed_controller_answers_without_a_server_error(string $short): void
    {
        $class = 'App\\Http\\Controllers\\' . $short;
        $this->assertIsObject(app($class), "{$short} is built by the container");
        if (isset(self::NO_ROUTE[$short])) {
            $this->assertNull($this->routeOf($class), $short . ': ' . self::NO_ROUTE[$short]);

            return;
        }
        $route = $this->routeOf($class);
        $this->assertNotNull($route, "{$short} has a route");
        $this->assertTrue(method_exists($class, $route->getActionMethod()), "{$short}::{$route->getActionMethod()} exists");

        $user = User::create(['name' => 'Owner Boss', 'email' => 'ceo@example.test', 'password' => 'secret-password']);
        $user->employeeProfile()->update(['role' => 'CEO']);
        $uri = preg_replace('/\{[^}]+\}/', '1', $route->uri());
        $method = in_array('GET', $route->methods(), true) ? 'GET' : $route->methods()[0];
        $response = $this->actingAs($user->fresh())->call($method, '/' . ltrim($uri, '/'), [], [], [], ['HTTP_ACCEPT' => 'application/json']);

        // 500 is a server error; a deliberate answer such as 503 "not linked" is not.
        $this->assertNotSame(500, $response->getStatusCode(), "{$method} /{$uri} ({$short}): " . mb_substr((string) $response->getContent(), 0, 400));
    }
}
