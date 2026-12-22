<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AutomationController;
use App\Http\Controllers\StaffFeedController;
use App\Http\Controllers\BotcakeChatController;

Route::post('/automation/macro-import', [AutomationController::class, 'macroImport']);

// Mga mensahe ng customer mula sa JSON API block ng Botcake (shared key, walang session o CSRF). GET din, kung
// naiwang GET ang block.
Route::match(['get', 'post'], '/botcake/chat', [BotcakeChatController::class, 'receive'])->middleware('throttle:botcake-chat');

// Spec 454: the server's own Meta app webhook (no session or CSRF). GET: Meta's handshake (verify token); POST: signed
// with the app secret (VerifyMetaSignature, 403 without an app or a valid signature).
Route::get('/meta/webhook', [\App\Http\Controllers\MetaWebhookController::class, 'verify']);
Route::post('/meta/webhook', [\App\Http\Controllers\MetaWebhookController::class, 'receive'])->middleware(\App\Http\Middleware\VerifyMetaSignature::class);
// Spec 454 S-11/S-12: Meta's deauthorize and data-deletion callbacks (signed_request with the app secret, 403 otherwise).
Route::post('/meta/deauthorize', [\App\Http\Controllers\MetaCallbackController::class, 'deauthorize'])->middleware('throttle:60,1');
Route::post('/meta/data-deletion', [\App\Http\Controllers\MetaCallbackController::class, 'deletion'])->middleware('throttle:60,1');

// Mga event ng Forbeast Gateway (pinirmahan ng webhook secret ng page, o ng GATEWAY_WEBHOOK_SECRET; walang session o CSRF).
Route::post('/gateway/events', [\App\Http\Controllers\GatewayEventController::class, 'receive']);
// Ang mga event ng pangalawang gateway (incepxionbot): sariling path, sinusuri ng sariling mga secret lang nito.
Route::post('/gateway/events/{gateway}', [\App\Http\Controllers\GatewayEventController::class, 'receive'])->whereIn('gateway', [\App\Services\Chatbot\Gateways::INCEPXIONBOT]);
// Ang mga botfield ng page, binabasa at pinapalitan mula sa Forbeast (pinirmahan ng webhook secret ng page lang, may timestamp).
Route::get('/gateway/pages/{metaPageId}/values', [\App\Http\Controllers\GatewayPageValuesController::class, 'show']);
Route::put('/gateway/pages/{metaPageId}/values', [\App\Http\Controllers\GatewayPageValuesController::class, 'update']);
// Ang template code ng flow mula sa Forbeast (parehong pirma ng page): basa ng code, at basa at pagtali ng flow ng page.
Route::get('/gateway/flow-codes/{code}', [\App\Http\Controllers\GatewayPageValuesController::class, 'flowCode']);
Route::get('/gateway/pages/{metaPageId}/flow', [\App\Http\Controllers\GatewayPageValuesController::class, 'pageFlow']);
Route::post('/gateway/pages/{metaPageId}/flow', [\App\Http\Controllers\GatewayPageValuesController::class, 'applyFlow']);
// Ang paglipat ng page sa pagitan ng dalawang partner site, inuutos ng Forbeast (pinirmahan ng FORBEAST_SITE_SECRET, may timestamp).
Route::prefix('/gateway/site/pages/{metaPageId}')->controller(\App\Http\Controllers\GatewaySiteController::class)->group(function () {
    Route::post('/adopt', 'adopt');
    Route::get('/export', 'export');
    Route::post('/import', 'import');
    Route::post('/hold', 'hold');
    Route::post('/release', 'release');
    Route::post('/activate', 'activate');
});

// Spec 357: Forbeast's signed, view-only reads of Replies, Results and the nav (their own signing, SiteReadGuard; off
// until the app_settings row site_read.actors lists an account). Every method reaches the guard, so all but GET get the
// API's own 405 answer.
Route::prefix('/gateway/site/reads')->middleware(\App\Http\Middleware\SiteReadGuard::class)->controller(\App\Http\Controllers\SiteReadController::class)->group(function () {
    Route::any('/replies', 'replies')->name('site-read.replies');
    Route::any('/results', 'results')->name('site-read.results');
    Route::any('/nav', 'nav')->name('site-read.nav');
    // Spec 388: the CPP table of the signing company, view only.
    Route::any('/cpp', 'cpp')->name('site-read.cpp');
    // Spec 393: one site page for the bot, by key (config/site_page_reads.php), for the signed site_user.
    Route::any('/page/{key}', [\App\Http\Controllers\SitePageReadController::class, 'show'])->where('key', '[^/]+')->name('site-read.page');
    // Spec 397: a page's export file (config/site_page_exports.php), the same checks as a page read.
    Route::any('/export/{key}', [\App\Http\Controllers\SitePageReadController::class, 'export'])->where('key', '[a-z0-9][a-z0-9-]{0,63}')->name('site-read.export');
});

// Spec 396: the one-time download of a Retrieve export, made by the signed `retrieve_export` page read. The 64-hex token
// is the only key (120 s, once, the person checked again); no cookies. CORS is the API's own (any origin, never
// credentials): the bot's browser fetches it directly, so the rows never pass through the bot.
Route::get('/gateway/site/exports/{token}', [\App\Http\Controllers\SiteExportController::class, 'show'])
    ->where('token', '[0-9a-f]{64}')->middleware('throttle:30,1,site-exports')->name('site-export.show');

// Read-only feed ng kusang lipat ng provider ng chatbot, para sa assistant ng owner (header X-CHATBOT-EVENTS-KEY, sariling key).
Route::get('/chatbot/provider-events', [\App\Http\Controllers\ChatbotProviderEventsController::class, 'index'])->middleware('throttle:30,1,chatbot-provider-events');
Route::get('/chatbot/health', [\App\Http\Controllers\ChatbotHealthController::class, 'json'])->middleware('throttle:30,1,chatbot-health');

// Read-only staff feed para sa assistant ng owner (header X-STAFF-FEED-KEY, sariling key).
Route::middleware('throttle:30,1')->group(function () {
    Route::get('/staff-status', [StaffFeedController::class, 'status']);
    Route::get('/staff-events', [StaffFeedController::class, 'events']);
});

// Read-only feed ng Set RTS% laban sa Projected RTS% ng bawat page+item, para sa assistant ng owner (header X-RTS-CHECK-KEY, sariling key).
Route::get('/owner/rts-check', [\App\Http\Controllers\OwnerRtsCheckController::class, 'index'])->middleware('throttle:30,1,owner-rts-check');

// Sulatan ng analyst ng Mira RTS% ng bawat page+item, may dahilan (header X-ANALYST-RTS-KEY, sariling key).
Route::post('/owner/analyst-rts', [\App\Http\Controllers\AnalystRtsController::class, 'store'])->middleware('throttle:30,1,owner-analyst-rts');

// Default example route (optional)
Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

// Spec 379: the identity API for the bot (accounts, roles, org chart; contract shared with Forbeast spec 090). Its own
// signing (SiteIdentityGuard, key forbeast-site-identity-v1); off (404) unless app_settings site_identity.enabled = 1.
Route::prefix('/gateway/site/identity')->middleware(\App\Http\Middleware\SiteIdentityGuard::class)
    ->controller(\App\Http\Controllers\SiteIdentity\SiteIdentityController::class)->name('site-identity.')->group(function () {
        Route::post('/sign-in', 'signIn')->name('sign-in');
        Route::post('/sign-in-google', 'signInGoogle')->name('sign-in-google');
        Route::get('/roles', 'roles')->name('roles');
        // Spec 419 amendment 3: the Assign roles screen (who may give which role to whom; one Save, all or nothing).
        Route::get('/roles/assignable', 'assignableRoles')->name('roles.assignable');
        Route::get('/users', 'users')->name('users');
        Route::post('/users', 'createUser')->name('users.create');
        Route::post('/users/roles', 'changeRoles')->name('users.roles');
        Route::get('/users/{id}', 'showUser')->name('users.show');
        Route::patch('/users/{id}', 'updateUser')->name('users.update');
        Route::post('/users/{id}/password', 'password')->name('users.password');
        Route::post('/users/{id}/deactivate', 'deactivate')->name('users.deactivate');
        Route::post('/users/{id}/reactivate', 'reactivate')->name('users.reactivate');
        Route::post('/users/{id}/google', 'linkGoogle')->name('users.google');
        Route::delete('/users/{id}/google', 'unlinkGoogle')->name('users.google.destroy');
        Route::get('/chart', 'chart')->name('chart');
        Route::put('/chart', 'importChart')->name('chart.import');
        // Spec 411: the team picker's pages, and the levels and role map as their own writes.
        Route::get('/chart/pages', 'chartPages')->name('chart.pages');
        // Spec 419 amendment 3: the org chart and role history.
        Route::get('/chart/history', 'chartHistory')->name('chart.history');
        Route::put('/chart/levels', 'chartLevels')->name('chart.levels');
        Route::put('/chart/roles', 'chartRoles')->name('chart.roles');
        // Spec 413b: the page access switch, for the bot's Levels and roles panel.
        Route::put('/chart/page-access', 'chartPageAccess')->name('chart.page-access');
        // Spec 411 amendment 2: a Page a team member connects on the bot joins their team.
        Route::post('/chart/team-pages/claim', 'claimTeamPage')->name('chart.team-pages.claim');
        Route::post('/chart/boxes', 'addBox')->name('chart.boxes');
        Route::patch('/chart/boxes/{box}', 'patchBox')->name('chart.boxes.update');
        Route::delete('/chart/boxes/{box}', 'removeBox')->name('chart.boxes.destroy');
        Route::post('/chart/moves', 'move')->name('chart.moves');
        // Spec 419b: where boxes were dragged on the canvas, and "Tidy up".
        Route::put('/chart/layout', 'chartLayout')->name('chart.layout');
        // Spec 392: the site's menu for one person and the one-time sign-on (also behind bot_sign_on.enabled).
        Route::get('/menu', 'menu')->name('menu');
        Route::post('/sign-on', 'signOn')->name('sign-on');
        Route::post('/sign-on/match', 'signOnMatch')->name('sign-on.match');
        // Spec 414: a company sign-up from a Gmail the bot verified (actor 0), and the platform admins' approval.
        Route::post('/signup/company', 'signupCompany')->name('signup.company');
        Route::get('/signup/status', 'signupStatus')->name('signup.status');
        // Spec 425: the bot's "Cancel request" for the Gmail it verified (actor 0).
        Route::post('/signup/cancel', 'signupCancel')->name('signup.cancel');
        Route::get('/platform/companies', 'platformCompanies')->name('platform.companies');
        Route::post('/platform/companies/{id}/approve', 'platformApprove')->whereNumber('id')->name('platform.companies.approve');
        Route::post('/platform/companies/{id}/reject', 'platformReject')->whereNumber('id')->name('platform.companies.reject');
        // Spec 436: a platform admin changes a company's business type (the company key in the path).
        Route::post('/platform/companies/{company}/business-type', 'platformBusinessType')->where('company', '[a-z0-9][a-z0-9_-]{0,63}')->name('platform.companies.business-type');
    });

// Spec 462: the company settings page for the bot (the site's page minus every card with keys), Owner and CEO only.
// Same signing and guard as every identity route.
Route::prefix('/gateway/site/identity/company-settings')->middleware(\App\Http\Middleware\SiteIdentityGuard::class)
    ->controller(\App\Http\Controllers\SiteIdentity\CompanySettingsIdentityController::class)->name('site-identity.company-settings')->group(function () {
        Route::get('/', 'show');
        Route::post('/profile', 'profile')->name('.profile');
        // Amendment 462-2: the logo (a JSON body with logo_base64) and its removal.
        Route::post('/logo', 'logo')->name('.logo');
        Route::delete('/logo', 'removeLogo')->name('.logo.destroy');
    });

// Spec 394: the signed page writes for the bot (SiteWriteGuard: its own key FORBEAST_SITE_WRITES_KEY, nonce,
// Idempotency-Key); off (404) unless app_settings site_writes.enabled = 1. Every method reaches the guard (405 but POST).
Route::any('/gateway/site/writes/{action}', [\App\Http\Controllers\SiteWriteController::class, 'handle'])
    ->where('action', '[a-z0-9][a-z0-9-]{0,63}')->middleware(\App\Http\Middleware\SiteWriteGuard::class)->name('site-write');

// Spec 421 (bot 109): the page settings screens of the bot, as the signed-in site user (PageSettingsApi; GET reads,
// POST writes). Same signing and guard as every identity route.
Route::match(['GET', 'POST'], '/gateway/site/identity/page-settings/{action}', [\App\Http\Controllers\SiteIdentity\PageSettingsIdentityController::class, 'handle'])
    ->where('action', '[a-z-]{1,30}')->middleware(\App\Http\Middleware\SiteIdentityGuard::class)->name('site-identity.page-settings');

// Spec 412: the bookings of the identity API for the bot (spec 106 on the bot): the same signing and guard as the identity
// routes, the actor's company and rights (BookingDesk).
Route::prefix('/gateway/site/identity/bookings')->middleware(\App\Http\Middleware\SiteIdentityGuard::class)
    ->controller(\App\Http\Controllers\SiteIdentity\BookingsIdentityController::class)->name('site-identity.bookings.')->group(function () {
        Route::get('/calendar', 'calendar')->name('calendar');
        Route::get('/day', 'day')->name('day');
        Route::get('/open-times', 'openTimes')->name('open-times');
        Route::get('/setup', 'setup')->name('setup');
        Route::put('/setup/services', 'services')->name('services');
        Route::put('/setup/staff', 'staff')->name('staff');
        Route::put('/setup/staff/{id}/hours', 'hours')->where('id', '[0-9]+')->name('hours');
        Route::put('/setup/settings', 'settings')->name('settings');
        // Spec 448: the desk's views (site 446 /bookings/data/*), Block time (site 444 /bookings/blocks), Raw data,
        // Calendar fields and Preview JSON (site 445 /bookings/raw*): the same data and refusals as the site's screens.
        Route::get('/schedule', 'schedule')->name('schedule');
        Route::get('/list', 'list')->name('list');
        Route::get('/attention', 'attention')->name('attention');
        Route::get('/slots', 'slots')->name('slots');
        Route::post('/blocks', 'block')->name('block');
        Route::get('/raw', 'raw')->name('raw');
        Route::post('/raw/fields', 'rawFields')->name('raw-fields');
        Route::post('/raw/preview', 'rawPreview')->name('raw-preview');
        Route::post('/', 'create')->name('create');
        Route::patch('/{id}', 'patch')->where('id', '[0-9]+')->name('patch');
    });