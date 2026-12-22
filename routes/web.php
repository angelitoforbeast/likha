<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\FromJntController;
use App\Http\Controllers\FromGsheetController;
use App\Http\Controllers\GoogleSheetImportController;
use App\Http\Controllers\GsheetSettingController;
use App\Http\Controllers\FromAdsManagerController;
use App\Http\Controllers\LikhaOrderImportController;
use App\Http\Controllers\LikhaOrderSettingController;
use App\Http\Controllers\CPPReportController;
use App\Http\Controllers\FacebookAdsController;
use App\Http\Controllers\AdsViewController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\OfflineAdController;
use App\Http\Controllers\AdsManagerController;
use App\Http\Controllers\RoleAssignmentController;
use App\Http\Controllers\MesSegregatorController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\MacroGsheetController;
use App\Http\Controllers\OrderTallyController;
use App\Http\Controllers\EverydayTaskController;
use App\Http\Controllers\AdsManagerReportController;
use App\Http\Controllers\AdCopyController;
use App\Http\Controllers\AdCampaignCreativeController;
use App\Http\Controllers\Checker2GsheetController;
use App\Http\Controllers\MacroOutputController;
use App\Http\Controllers\PageSenderMappingController;
use App\Http\Controllers\JntCheckerController;
use App\Http\Controllers\JntUploadController;
use App\Http\Controllers\JntUploadV2Controller;
use App\Http\Controllers\SystemMonitorController;
use App\Http\Controllers\PancakeSubscriptionCheckerController;
use App\Http\Controllers\AdsManagerCampaignsController;
use App\Http\Controllers\AdsInsightsController;
use App\Http\Controllers\GPTAdGeneratorController;
use App\Http\Controllers\JntHoldController;
use App\Http\Controllers\JntHoldDownloadController;
use App\Http\Controllers\ItemCogsController;
use App\Http\Controllers\SummaryOverallController;
use App\Http\Controllers\OwnerPrivateController;
use App\Http\Controllers\JntOndelController;
use App\Http\Controllers\JntRemittanceController;
use App\Http\Controllers\SalesDeclarationController;
use App\Http\Controllers\FeeSettingController;
use App\Http\Controllers\JntShippedController;
use App\Http\Controllers\JntReturnScannedController;
use App\Http\Controllers\JntReturnReconciliationController;
use App\Http\Controllers\JntReturnInventoryController;
use App\Http\Controllers\Encoder\Checker1SummaryController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PaymentActivityController;
use App\Http\Controllers\AdAccountController;
use App\Http\Controllers\Pancake\RetrieveOrdersController;
use App\Http\Controllers\BotcakePsidGsheetController;
use App\Http\Controllers\PageSettingController;
use App\Http\Controllers\ChatblastBroadcastController;
use App\Http\Controllers\ChatblastCampaignController;
use App\Http\Controllers\ChatblastChatController;
use App\Http\Controllers\ChatblastController;
use App\Http\Controllers\ChatblastMessageController;
use App\Http\Controllers\BotcakeCustomersController;
use App\Http\Controllers\PsidCoverageController;
use App\Http\Controllers\JntStatusController;
use App\Http\Controllers\Encoder\Tools\AiController;
use App\Http\Controllers\JntChatblastGsheetController;
use App\Http\Controllers\Security\AllowedIpController;
use App\Http\Controllers\MacroOutputPageNameController;
use App\Http\Controllers\JntAccountController;
use App\Http\Controllers\PancakeConversationController;
use App\Http\Controllers\JntStickerController;
use App\Http\Controllers\EncoderPendingRateController;
use App\Http\Controllers\PancakePageIdMappingController;
use App\Http\Controllers\JntStickerSegregatorController;
use App\Http\Controllers\PancakeRetrieve2Controller;
use App\Http\Controllers\JntAddressController;
use App\Http\Controllers\JntShipmentController;
use App\Http\Controllers\JntOrderUiController;
use App\Http\Controllers\JntWaybillController;
use App\Http\Controllers\JntOrderManagementController;
use App\Http\Controllers\PancakeConversationIndexController;
use App\Http\Controllers\JntWaybillPrintController;
use App\Http\Controllers\JntWaybillFilesController;
use App\Http\Controllers\Jnt\SenderAddressController;
use App\Http\Controllers\Jnt\Waybills\SenderNameController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\PhoneWhitelistController;
use App\Http\Controllers\ValidationListController;
// use App\Http\Controllers\AutomationController;
use App\Models\Role;

// ✅ Public routes

Route::middleware(['web','auth'])->get('/debug/ip', function () {
    return response()->json([
        'ip'  => request()->ip(),
        'ips' => request()->ips(),
        'xff' => request()->header('x-forwarded-for'),
        'xri' => request()->header('x-real-ip'),
    ]);
});

Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
Route::post('/login', [LoginController::class, 'login']);
// No public sign-up (spec 298): accounts are made at /accounts/create by a CEO or Marketing - OIC.
// The old /registerlogin (GET and POST) only sends to /login: no form, no account.
Route::redirect('/registerlogin', '/login');

// Spec 392: signing in once from incepxionbot (a one-time ticket the bot asked for); off unless bot_sign_on.enabled.
Route::get('/auth/bot-sign-on', \App\Http\Controllers\Auth\BotSignOnController::class)->middleware('throttle:30,1')->name('auth.bot-sign-on');

// ✅ Logout
Route::post('/logout', [LoginController::class, 'logout'])->name('logout')->middleware('auth');

// Spec 391: "Sign in with Google" and linking one's own Gmail. Every route is 404 until GOOGLE_SIGNIN_CLIENT_ID and
// GOOGLE_SIGNIN_CLIENT_SECRET are both set (GoogleSignInOn runs first). link and unlink need a signed-in person: checked in the
// controller, after the 404 (the auth middleware would run before GoogleSignInOn).
Route::prefix('auth/google')->name('auth.google.')->middleware(\App\Http\Middleware\GoogleSignInOn::class)
    ->controller(\App\Http\Controllers\Auth\GoogleSignInController::class)->group(function () {
        Route::get('/redirect', 'redirect')->middleware('throttle:30,1')->name('redirect');
        Route::get('/callback', 'callback')->middleware('throttle:30,1')->name('callback');
        Route::post('/link', 'link')->middleware(['allowed_ip', 'throttle:30,1'])->name('link');
        Route::post('/unlink', 'unlink')->middleware(['allowed_ip', 'throttle:30,1'])->name('unlink');
    });

// Spec 414: "Create your company" for a Google account with no account here (the Google callback opens it), and the
// waiting page. 404 while Google sign-in is off. Every page needs the session's verified Google identity.
Route::prefix('signup')->name('signup.')->middleware(\App\Http\Middleware\GoogleSignInOn::class)
    ->controller(\App\Http\Controllers\CompanySignupController::class)->group(function () {
        Route::get('/company', 'form')->middleware('throttle:60,1')->name('form');
        Route::post('/company', 'store')->middleware('throttle:10,60')->name('store');
        Route::get('/status', 'status')->middleware('throttle:60,1')->name('status');
        Route::post('/cancel', 'cancel')->middleware('throttle:30,1')->name('cancel');
        Route::get('/logo', 'logo')->middleware('throttle:60,1')->name('logo');
    });

// Spec 414: the platform admins' screen (404 for everyone else) and amendment 414-1's company profile (Owner and CEO).
// Amendment 441-2: on the platform's own host only (PlatformHostOnly: 404 on likhaaitech.com, even for a platform admin).
Route::middleware([\App\Http\Middleware\PlatformHostOnly::class, 'auth', \App\Http\Middleware\PlatformAdminOnly::class, 'allowed_ip'])->prefix('platform/companies')->name('platform.companies.')
    ->controller(\App\Http\Controllers\PlatformCompaniesController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/new', 'store')->middleware('throttle:30,1')->name('store'); // amendment 414-2: New company
        Route::post('/{id}/approve', 'approve')->whereNumber('id')->middleware('throttle:60,1')->name('approve');
        Route::post('/{id}/reject', 'reject')->whereNumber('id')->middleware('throttle:60,1')->name('reject');
        Route::get('/{id}/logo', 'logo')->whereNumber('id')->name('logo');
        // Spec 436: the platform admins change a company's business type (nobody else can).
        Route::post('/{slug}/business-type', 'businessType')->where('slug', '[a-z0-9][a-z0-9_-]{0,63}')->middleware('throttle:30,1')->name('business-type');
        // Spec 456: where Generate may first show the shipping fee (Main Flow only, or any step), per company.
        Route::post('/{slug}/shipping-display', 'shippingDisplay')->where('slug', '[a-z0-9][a-z0-9_-]{0,63}')->middleware('throttle:30,1')->name('shipping-display');
        Route::post('/admins', 'addAdmin')->middleware('throttle:30,1')->name('admins.add');
        Route::post('/admins/{id}/remove', 'removeAdmin')->whereNumber('id')->middleware('throttle:30,1')->name('admins.remove');
    });
// Spec 441: the default flow of each business type, the platform admins' (404 for everyone else). Amendment 441-1: on
// the platform's own host only (incepxion.pro; 404 on likhaaitech.com, even for a platform admin).
Route::middleware([\App\Http\Middleware\PlatformHostOnly::class, 'auth', \App\Http\Middleware\PlatformAdminOnly::class, 'allowed_ip'])->prefix('platform/page-defaults')->name('platform.page-defaults.')
    ->controller(\App\Http\Controllers\PlatformDefaultFlowController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'save')->middleware('throttle:60,1')->name('save');
        Route::post('/remove', 'remove')->middleware('throttle:60,1')->name('remove');
        Route::post('/generic-booking-flow', 'genericBookingFlow')->middleware('throttle:10,1')->name('generic-booking-flow');
        // Spec 456: the Generate templates (one set for every company): an edit, or back to the house text.
        Route::post('/templates', 'saveTemplate')->middleware('throttle:60,1')->name('templates.save');
        Route::post('/templates/reset', 'resetTemplate')->middleware('throttle:60,1')->name('templates.reset');
        Route::get('/history', 'history')->name('history');
    });
// Spec 454 part E: the server's own Meta app values, for the platform admins (404 for everyone else, as its siblings), on the
// platform's own host only (as the other platform screens).
Route::middleware([\App\Http\Middleware\PlatformHostOnly::class, 'auth', \App\Http\Middleware\PlatformAdminOnly::class, 'allowed_ip'])->prefix('platform/meta-app')->name('platform.meta-app')
    ->controller(\App\Http\Controllers\PlatformMetaAppController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'save')->middleware('throttle:30,1')->name('.save');
    });
// Spec 454: the public pages the server's Meta app links to (privacy policy, terms, data deletion, a deletion request's
// status). Amendment 454-1: 404 on a server without a Meta app.
Route::get('/privacy', [\App\Http\Controllers\MetaLegalController::class, 'privacy'])->name('meta.privacy');
Route::get('/terms', [\App\Http\Controllers\MetaLegalController::class, 'terms'])->name('meta.terms');
Route::get('/data-deletion', [\App\Http\Controllers\MetaLegalController::class, 'deletion'])->name('meta.data-deletion');
Route::get('/meta/data-deletion/{code}', [\App\Http\Controllers\MetaCallbackController::class, 'status'])->middleware('throttle:60,1')->name('meta.data-deletion.status');
// Spec 454 S-02/S-11: the company's pages on the server's Meta app (Owner and CEOs; 403 for everyone else).
Route::middleware(['auth', 'allowed_ip'])->prefix('meta/pages')->controller(\App\Http\Controllers\MetaPagesController::class)->name('meta.pages')->group(function () {
    Route::get('/', 'index');
    Route::get('/connect', 'connect')->middleware('throttle:30,1')->name('.connect');
    Route::get('/callback', 'callback')->middleware('throttle:30,1')->name('.callback');
    Route::post('/connect', 'store')->middleware('throttle:30,1')->name('.store');
    Route::post('/disconnect', 'disconnect')->middleware('throttle:30,1')->name('.disconnect');
});
Route::middleware(['auth', 'allowed_ip'])->group(function () {
    Route::get('/company/profile', [\App\Http\Controllers\CompanyProfileController::class, 'edit'])->name('company.profile');
    Route::post('/company/profile', [\App\Http\Controllers\CompanyProfileController::class, 'update'])->middleware('throttle:30,1')->name('company.profile.update');
    // Spec 462: the company's values in one place (Owner and CEO; 403 for everyone else). GET /company/profile comes here.
    Route::get('/company/settings', [\App\Http\Controllers\CompanySettingsController::class, 'index'])->name('company.settings');
});
// Spec 462: the company's stored logo, by a signed link only (the settings page and the bot's identity API make it).
Route::get('/company/logo/{company}', [\App\Http\Controllers\CompanySettingsController::class, 'logo'])
    ->where('company', '[a-z0-9][a-z0-9_-]{0,63}')->middleware(['signed', 'throttle:60,1'])->name('company.logo');

Route::get('/assign-roles', [RoleAssignmentController::class, 'index'])->middleware('auth');
// Spec 419 amendment 3: the page's one Save (every change checked, all or nothing). Before /{id}.
Route::post('/assign-roles/save', [RoleAssignmentController::class, 'save'])->middleware(['auth', 'throttle:60,1']);
Route::post('/assign-roles/{id}',[RoleAssignmentController::class, 'update'])->middleware('auth');

// 100 GPT generations per hour per IP — protects OpenAI billing from runaway loops.
// Bumped from 20 → 100 (5x) per user request — limit was hitting normal users.
Route::post('/api/generate-gpt-summary', [GPTAdGeneratorController::class, 'generate'])
    ->middleware('throttle:100,60');
Route::get('/gpt-ad-generator', [GPTAdGeneratorController::class, 'showGeneratorForm']);
Route::get('/gpt-ad-generator/history', [GPTAdGeneratorController::class, 'history'])
    ->name('gpt.history');
Route::get('/gpt-ad-generator/history/{id}', [GPTAdGeneratorController::class, 'historyDetail'])
    ->whereNumber('id')
    ->name('gpt.history.detail');
// Save the base prompt (append-only into gpt_prompts table). Throttled tighter.
Route::post('/gpt-ad-generator/prompt', [GPTAdGeneratorController::class, 'savePrompt'])
    ->middleware('throttle:10,60')
    ->name('gpt.prompt.save');
Route::get('/gpt-ad-generator/prompt-history', [GPTAdGeneratorController::class, 'promptHistory'])
    ->name('gpt.prompt.history');
Route::get('/gpt-ad-generator/prompt-history/{id}', [GPTAdGeneratorController::class, 'promptVersion'])
    ->whereNumber('id')
    ->name('gpt.prompt.version');
Route::post('/gpt-ad-generator/prompt-history/{id}/restore', [GPTAdGeneratorController::class, 'promptRestore'])
    ->whereNumber('id')
    ->middleware('throttle:30,1')
    ->name('gpt.prompt.restore');
// Suggestions are cached 5min, but still throttle to 60/min/IP for safety.
Route::get('/ad-copy-suggestions', [GPTAdGeneratorController::class, 'loadAdCopySuggestions'])
    ->middleware('throttle:60,1')
    ->name('gpt.suggestions');

// ── Video analysis endpoints for the GPT Ad Generator ──────────────────
// Hash check (cheap, frequent) — pre-upload dedup probe.
Route::post('/gpt-ad-generator/check-video-hash', [GPTAdGeneratorController::class, 'checkVideoHash'])
    ->middleware('throttle:120,1')
    ->name('gpt.video.check');
// Heavy endpoint — uploads + runs ffmpeg + OpenAI calls. Tighter throttle.
Route::post('/gpt-ad-generator/analyze-video', [GPTAdGeneratorController::class, 'analyzeVideo'])
    ->middleware('throttle:20,60')
    ->name('gpt.video.analyze');
Route::get('/gpt-ad-generator/video-analysis/{id}', [GPTAdGeneratorController::class, 'getVideoAnalysis'])
    ->whereNumber('id')
    ->name('gpt.video.get');
Route::get('/gpt-ad-generator/video-history', [GPTAdGeneratorController::class, 'videoHistory'])
    ->name('gpt.video.history');

// ✅ Ondel Counter
Route::get('/jnt/ondel', [JntOndelController::class, 'index'])->name('jnt.ondel');
Route::post('/jnt/ondel/process', [JntOndelController::class, 'process'])->name('jnt.ondel.process');


// Route::post('/automation/macro-import', [AutomationController::class, 'macroImport']);







// ✅ Protected routes

// ✅ Daily Checklist
Route::middleware(['web','auth'])->prefix('checklist')->name('checklist.')->group(function () {
    Route::get('/', [\App\Http\Controllers\ChecklistController::class, 'index'])->name('index');
    Route::get('/manage', [\App\Http\Controllers\ChecklistController::class, 'manage'])->name('manage');
    Route::get('/manage/history', [\App\Http\Controllers\ChecklistController::class, 'history'])->name('history');
    Route::get('/report', [\App\Http\Controllers\ChecklistController::class, 'report'])->name('report');
    // Marketing head (spec 293): CEO lang ang nagre-review ng AI follow-ups
    Route::get('/ai-followups', [\App\Http\Controllers\ChecklistAiFollowupController::class, 'index'])->name('ai-followups');
    Route::post('/ai-followups/settings', [\App\Http\Controllers\ChecklistAiFollowupController::class, 'settings'])->name('ai-followups.settings');
    Route::post('/ai-followups/{followup}/approve', [\App\Http\Controllers\ChecklistAiFollowupController::class, 'approve'])->whereNumber('followup')->name('ai-followups.approve');
    Route::post('/ai-followups/{followup}/edit', [\App\Http\Controllers\ChecklistAiFollowupController::class, 'edit'])->whereNumber('followup')->name('ai-followups.edit');
    Route::post('/ai-followups/{followup}/reject', [\App\Http\Controllers\ChecklistAiFollowupController::class, 'reject'])->whereNumber('followup')->name('ai-followups.reject');
    Route::post('/ai-followups/{followup}/chat', [\App\Http\Controllers\ChecklistAiFollowupController::class, 'chat'])->whereNumber('followup')->name('ai-followups.chat');
    Route::post('/{task}/submit', [\App\Http\Controllers\ChecklistController::class, 'submit'])->name('submit');
    Route::delete('/submission/{submission}', [\App\Http\Controllers\ChecklistController::class, 'deleteSubmission'])->name('delete-submission');
    Route::delete('/files/{file}', [\App\Http\Controllers\ChecklistController::class, 'deleteFile'])->name('delete-file');
    Route::post('/tasks', [\App\Http\Controllers\ChecklistController::class, 'storeTask'])->name('store-task');
    Route::patch('/tasks/{task}', [\App\Http\Controllers\ChecklistController::class, 'updateTask'])->name('update-task');
    Route::delete('/tasks/{task}', [\App\Http\Controllers\ChecklistController::class, 'destroyTask'])->name('destroy-task');
    Route::post('/tasks/{task}/duplicate', [\App\Http\Controllers\ChecklistController::class, 'duplicateTask'])->name('duplicate-task');
    Route::post('/tasks/reorder', [\App\Http\Controllers\ChecklistController::class, 'reorderTasks'])->name('reorder');
    Route::post('/tasks/bulk-assign', [\App\Http\Controllers\ChecklistController::class, 'bulkAssign'])->name('bulk-assign');
    Route::post('/tasks/bulk-type', [\App\Http\Controllers\ChecklistController::class, 'bulkType'])->name('bulk-type');
    Route::post('/tasks/bulk-submission-type', [\App\Http\Controllers\ChecklistController::class, 'bulkSubmissionType'])->name('bulk-submission-type');
    Route::post('/submission/{submission}/analyze', [\App\Http\Controllers\ChecklistController::class, 'analyzeSubmission'])->name('analyze');
    Route::get('/submission/{submission}/analysis-logs', [\App\Http\Controllers\ChecklistController::class, 'getAnalysisLogs'])->name('analysis-logs');
    Route::post('/submission/{submission}/approval-check', [\App\Http\Controllers\ChecklistController::class, 'approvalCheck'])->name('approval-check');
    Route::get('/submission/{submission}/approval-logs', [\App\Http\Controllers\ChecklistController::class, 'getApprovalLogs'])->name('approval-logs');
    Route::post('/submission/{submission}/approval-override', [\App\Http\Controllers\ChecklistController::class, 'approvalOverride'])->name('approval-override');
});

// Allow any authenticated user to view the Allowed IPs page (no IP check)
Route::middleware(['web','auth'])->group(function () {
    Route::get('/allowed-ips', [AllowedIpController::class, 'index'])->name('allowed_ips.index');
    Route::post('/allowed-ips', [AllowedIpController::class, 'store'])->name('allowed_ips.store');
    Route::put('/allowed-ips/{allowedIp}', [AllowedIpController::class, 'update'])->name('allowed_ips.update');
    Route::delete('/allowed-ips/{allowedIp}', [AllowedIpController::class, 'destroy'])->name('allowed_ips.destroy');
});

Route::middleware(['web','auth','allowed_ip'])->group(function () {



 // ✅ Allowed IPs (CEO only) - same style as /cpp
Route::get('/allowed-ips', function () {
    // Allow any authenticated user to access the page; controller will
    // still restrict which rows are visible (CEO sees all, others see their own).
    return app(AllowedIpController::class)->index();
})->name('allowed_ips.index');

Route::post('/allowed-ips', function () {
    $role = auth()->user()->employeeProfile?->role;
    // Spec 419-6: only the roles that had it before 419; no new role.
    if (!$role || (!\App\Support\AccountRoles::isCeoOrOwner($role) && !in_array($role, ['Data Encoder - OIC', 'Marketing - OIC']))) abort(403);

    return app(AllowedIpController::class)->store(request());
})->name('allowed_ips.store');

Route::put('/allowed-ips/{allowedIp}', function (\App\Models\AllowedIp $allowedIp) {
    $role = auth()->user()->employeeProfile?->role;
    if (!$role || !\App\Support\AccountRoles::isCeoOrOwner($role)) abort(403);

    return app(AllowedIpController::class)->update(request(), $allowedIp);
})->name('allowed_ips.update');

Route::delete('/allowed-ips/{allowedIp}', function (\App\Models\AllowedIp $allowedIp) {
    $role = auth()->user()->employeeProfile?->role;
    if (!$role || !\App\Support\AccountRoles::isCeoOrOwner($role)) abort(403);

    return app(AllowedIpController::class)->destroy($allowedIp);
})->name('allowed_ips.destroy');

   




Route::get('/encoder/tools/ai', [AiController::class, 'index'])->name('encoder.tools.ai');
Route::post('/encoder/tools/ai/run', [AiController::class, 'run'])->name('encoder.tools.ai.run');
Route::get('/encoder/tools/ai/health', [AiController::class, 'health'])->middleware('auth');


// /chatblast: order updates sa customer sa Botcake. Access ayon sa /owner/nav-settings (NavAccess, sa controller).
Route::middleware(['web', 'auth', 'allowed_ip'])->prefix('chatblast')->name('chatblast.')->group(function () {
    Route::get('/', [ChatblastController::class, 'index'])->name('index');            // To send
    Route::get('/needs-setup.json', [ChatblastController::class, 'needsSetup'])->name('needs-setup');
    Route::get('/history', [ChatblastController::class, 'history'])->name('history'); // History (naproseso na)
    Route::get('/list', [ChatblastController::class, 'list'])->name('list');
    Route::get('/messages/{id}', [ChatblastController::class, 'show'])->whereNumber('id')->name('show');
    Route::get('/chats', [ChatblastChatController::class, 'index'])->name('chats');                     // Chats (mula sa Botcake)
    Route::get('/chats/customer', [ChatblastChatController::class, 'customer'])->name('chats.customer');
    Route::post('/build', [ChatblastController::class, 'build'])->middleware('throttle:10,1,chatblast-build')->name('build');
    Route::post('/send', [ChatblastController::class, 'send'])->middleware('throttle:60,1,chatblast-send')->name('send');
    Route::post('/send-filtered', [ChatblastController::class, 'sendFiltered'])->middleware('throttle:10,1,chatblast-send-filtered')->name('send-filtered');
    Route::post('/retry-failed', [ChatblastController::class, 'retryFailed'])->middleware('throttle:10,1,chatblast-retry')->name('retry-failed');
    Route::post('/pause', [ChatblastController::class, 'pause'])->middleware('throttle:30,1,chatblast-control')->name('pause');
    Route::post('/resume', [ChatblastController::class, 'resume'])->middleware('throttle:30,1,chatblast-control')->name('resume');
    Route::post('/test', [ChatblastController::class, 'test'])->middleware('throttle:20,1,chatblast-test')->name('test');
    Route::get('/test-psid', [ChatblastController::class, 'searchTestPsid'])->middleware('throttle:60,1,chatblast-test-psid')->name('test-psid.search');
    Route::post('/test-psid', [ChatblastController::class, 'saveTestPsid'])->middleware('throttle:20,1,chatblast-test-psid-save')->name('test-psid.save');

    // Broadcast (spec 263): one message to a chosen audience of PSIDs; the throttles of the send routes above.
    Route::prefix('broadcast')->name('broadcast.')->group(function () {
        Route::get('/', [ChatblastBroadcastController::class, 'index'])->name('index');
        Route::get('/data', [ChatblastBroadcastController::class, 'data'])->name('data');
        Route::post('/flows', [ChatblastBroadcastController::class, 'flows'])->middleware('throttle:30,1,chatblast-broadcast-flows')->name('flows');
        Route::post('/preview', [ChatblastBroadcastController::class, 'preview'])->middleware('throttle:60,1,chatblast-broadcast-preview')->name('preview');
        Route::post('/{id}/count', [ChatblastBroadcastController::class, 'count'])->whereNumber('id')->middleware('throttle:200,1,chatblast-broadcast-count')->name('count');
        Route::get('/{id}/progress', [ChatblastBroadcastController::class, 'progress'])->whereNumber('id')->name('progress');
        Route::post('/{id}/test', [ChatblastBroadcastController::class, 'test'])->whereNumber('id')->middleware('throttle:20,1,chatblast-test')->name('test');
        Route::post('/{id}/start', [ChatblastBroadcastController::class, 'start'])->whereNumber('id')->middleware('throttle:10,1,chatblast-send-filtered')->name('start');
        Route::post('/{id}/pause', [ChatblastBroadcastController::class, 'pause'])->whereNumber('id')->middleware('throttle:30,1,chatblast-control')->name('pause');
        Route::post('/{id}/resume', [ChatblastBroadcastController::class, 'resume'])->whereNumber('id')->middleware('throttle:30,1,chatblast-control')->name('resume');
        Route::post('/{id}/stop', [ChatblastBroadcastController::class, 'stop'])->whereNumber('id')->middleware('throttle:30,1,chatblast-control')->name('stop');
        Route::post('/{id}/cap', [ChatblastBroadcastController::class, 'cap'])->whereNumber('id')->middleware('throttle:30,1,chatblast-control')->name('cap');
    });

    // Mga mensahe (gaya ng flow sa Botcake): /chatblast/campaigns.
    Route::prefix('campaigns')->name('campaigns.')->group(function () {
        Route::get('/', [ChatblastMessageController::class, 'index'])->name('index');
        Route::get('/data', [ChatblastMessageController::class, 'data'])->name('data');
        Route::get('/flow', [ChatblastCampaignController::class, 'flow'])->middleware('throttle:30,1,chatblast-campaign-flow')->name('flow');
    });
    Route::prefix('messages')->name('messages.')->group(function () {
        Route::post('/', [ChatblastMessageController::class, 'store'])->middleware('throttle:30,1,chatblast-message-create')->name('store');
        Route::post('/{id}', [ChatblastMessageController::class, 'rename'])->whereNumber('id')->middleware('throttle:60,1,chatblast-message-update')->name('rename');
        Route::delete('/{id}', [ChatblastMessageController::class, 'destroy'])->whereNumber('id')->middleware('throttle:20,1,chatblast-message-delete')->name('destroy');
        Route::post('/{id}/duplicate', [ChatblastMessageController::class, 'duplicate'])->whereNumber('id')->middleware('throttle:30,1,chatblast-message-create')->name('duplicate');
        Route::post('/{id}/text', [ChatblastMessageController::class, 'text'])->whereNumber('id')->middleware('throttle:120,1,chatblast-message-text')->name('text');
        Route::post('/{id}/version', [ChatblastMessageController::class, 'addVersion'])->whereNumber('id')->middleware('throttle:60,1,chatblast-message-rows')->name('version');
        Route::post('/{id}/remove-version', [ChatblastMessageController::class, 'removeVersion'])->whereNumber('id')->middleware('throttle:60,1,chatblast-message-rows')->name('remove-version');
    });

    // Mga sequence (gaya ng sequence sa Botcake): /chatblast/sequence.
    Route::prefix('sequence')->name('sequence.')->group(function () {
        Route::get('/', [ChatblastCampaignController::class, 'index'])->name('index');
        Route::get('/data', [ChatblastCampaignController::class, 'data'])->name('data');
        Route::post('/', [ChatblastCampaignController::class, 'store'])->middleware('throttle:20,1,chatblast-campaign-create')->name('store');
        Route::post('/{id}', [ChatblastCampaignController::class, 'update'])->whereNumber('id')->middleware('throttle:60,1,chatblast-campaign-update')->name('update');
        Route::delete('/{id}', [ChatblastCampaignController::class, 'destroy'])->whereNumber('id')->middleware('throttle:20,1,chatblast-campaign-delete')->name('destroy');
        Route::post('/{id}/step', [ChatblastCampaignController::class, 'addStep'])->whereNumber('id')->middleware('throttle:60,1,chatblast-campaign-steps')->name('step');
        Route::post('/{id}/remove-step', [ChatblastCampaignController::class, 'removeStep'])->whereNumber('id')->middleware('throttle:60,1,chatblast-campaign-steps')->name('remove-step');
        Route::post('/{id}/move', [ChatblastCampaignController::class, 'move'])->whereNumber('id')->middleware('throttle:60,1,chatblast-campaign-steps')->name('move');
        Route::post('/{id}/step-message', [ChatblastCampaignController::class, 'stepMessage'])->whereNumber('id')->middleware('throttle:60,1,chatblast-campaign-steps')->name('step-message');
        Route::post('/{id}/step-times', [ChatblastCampaignController::class, 'stepTimes'])->whereNumber('id')->middleware('throttle:60,1,chatblast-campaign-steps')->name('step-times');
    });
});

// /chatbot: ang sariling chatbot. Flow (/chatbot, ang editor), Page settings (/chatbot/pages: On/Off, FLOW, botfields),
// Chats, Replies at Test. Access gaya ng /chatblast (403 sa iba); ang On/Off, ang pagdagdag ng page at ang Connections
// (token, Test, chat block) ay CEO, Marketing - OIC at Marketing lang, at bawat kilos ay nasa Changes ng page.
Route::middleware(['web', 'auth', 'allowed_ip'])->prefix('chatbot')->name('chatbot.')->group(function () {
    Route::get('/', [\App\Http\Controllers\ChatbotFlowController::class, 'index'])->name('index');
    Route::post('/flows', [\App\Http\Controllers\ChatbotFlowController::class, 'store'])->middleware('throttle:30,1,chatbot-flows')->name('flows.store');
    Route::get('/flows/{id}', [\App\Http\Controllers\ChatbotFlowController::class, 'edit'])->whereNumber('id')->name('flows.edit');
    Route::get('/flows/{id}/graph', [\App\Http\Controllers\ChatbotFlowController::class, 'graph'])->whereNumber('id')->name('flows.graph');
    Route::put('/flows/{id}/graph', [\App\Http\Controllers\ChatbotFlowController::class, 'saveGraph'])->whereNumber('id')->middleware('throttle:120,1,chatbot-graph')->name('flows.save');
    Route::post('/flows/{id}/publish', [\App\Http\Controllers\ChatbotFlowController::class, 'publish'])->whereNumber('id')->middleware('throttle:30,1,chatbot-flows')->name('flows.publish');
    Route::post('/flows/{id}/discard', [\App\Http\Controllers\ChatbotFlowController::class, 'discard'])->whereNumber('id')->middleware('throttle:30,1,chatbot-flows')->name('flows.discard');
    Route::get('/flows/{id}/versions', [\App\Http\Controllers\ChatbotFlowController::class, 'versions'])->whereNumber('id')->name('flows.versions');
    Route::post('/flows/{id}/versions/{version}/restore', [\App\Http\Controllers\ChatbotFlowController::class, 'restore'])->whereNumber(['id', 'version'])->middleware('throttle:30,1,chatbot-flows')->name('flows.restore');
    Route::post('/flows/{id}/rename', [\App\Http\Controllers\ChatbotFlowController::class, 'rename'])->whereNumber('id')->middleware('throttle:30,1,chatbot-flows')->name('flows.rename');
    Route::post('/flows/{id}/duplicate', [\App\Http\Controllers\ChatbotFlowController::class, 'duplicate'])->whereNumber('id')->middleware('throttle:30,1,chatbot-flows')->name('flows.duplicate');
    Route::delete('/flows/{id}', [\App\Http\Controllers\ChatbotFlowController::class, 'destroy'])->whereNumber('id')->middleware('throttle:30,1,chatbot-flows')->name('flows.destroy');
    // Ang template code ng flow (ipinapaste sa Forbeast): gawa o palit (POST) at bawi (DELETE).
    Route::post('/flows/{id}/code', [\App\Http\Controllers\ChatbotFlowController::class, 'issueCode'])->whereNumber('id')->middleware('throttle:30,1,chatbot-flows')->name('flows.code');
    Route::delete('/flows/{id}/code', [\App\Http\Controllers\ChatbotFlowController::class, 'revokeCode'])->whereNumber('id')->middleware('throttle:30,1,chatbot-flows')->name('flows.code.revoke');
    Route::get('/sheet', [\App\Http\Controllers\ChatbotSheetController::class, 'info'])->middleware('throttle:30,1,chatbot-sheet')->name('sheet.info');
    Route::get('/flows/{id}/sheet-customers', [\App\Http\Controllers\ChatbotSheetController::class, 'customers'])->whereNumber('id')->middleware('throttle:30,1,chatbot-sheet-customers')->name('flows.sheet-customers');
    Route::post('/flows/{id}/sheet-preview', [\App\Http\Controllers\ChatbotSheetController::class, 'preview'])->whereNumber('id')->middleware('throttle:60,1,chatbot-sheet-preview')->name('flows.sheet-preview');

    Route::get('/chats', [ChatblastChatController::class, 'index'])->name('chats');
    Route::get('/chats/customer', [ChatblastChatController::class, 'customer'])->name('chats.customer');
    Route::get('/inbox', [\App\Http\Controllers\ChatbotInboxController::class, 'index'])->name('inbox');
    Route::get('/inbox/conversations', [\App\Http\Controllers\ChatbotInboxController::class, 'conversations'])->middleware('throttle:120,1,chatbot-inbox-list')->name('inbox.conversations');
    Route::get('/inbox/field-keys', [\App\Http\Controllers\ChatbotInboxController::class, 'fieldKeys'])->middleware('throttle:60,1,chatbot-inbox-fields')->name('inbox.field-keys');
    Route::get('/inbox/thread', [\App\Http\Controllers\ChatbotInboxController::class, 'thread'])->middleware('throttle:240,1,chatbot-inbox-thread')->name('inbox.thread');
    Route::get('/inbox/panel', [\App\Http\Controllers\ChatbotInboxController::class, 'panel'])->middleware('throttle:120,1,chatbot-inbox-panel')->name('inbox.panel');
    Route::post('/inbox/send', [\App\Http\Controllers\ChatbotInboxController::class, 'send'])->middleware('throttle:30,1,chatbot-inbox-send')->name('inbox.send');
    Route::post('/inbox/pause', [\App\Http\Controllers\ChatbotInboxController::class, 'pause'])->middleware('throttle:60,1,chatbot-inbox-pause')->name('inbox.pause');
    Route::post('/inbox/roles', [\App\Http\Controllers\ChatbotInboxController::class, 'roles'])->middleware('throttle:30,1,chatbot-inbox-roles')->name('inbox.roles');
    Route::post('/inbox/sequence', [\App\Http\Controllers\ChatbotInboxController::class, 'sequence'])->middleware('throttle:60,1,chatbot-inbox-sequence')->name('inbox.sequence');
    Route::get('/sequences', [\App\Http\Controllers\ChatbotSequenceController::class, 'index'])->name('sequences.index');
    Route::post('/sequences', [\App\Http\Controllers\ChatbotSequenceController::class, 'store'])->middleware('throttle:30,1,chatbot-sequences')->name('sequences.store');
    Route::get('/sequences/{id}', [\App\Http\Controllers\ChatbotSequenceController::class, 'edit'])->whereNumber('id')->name('sequences.edit');
    Route::put('/sequences/{id}', [\App\Http\Controllers\ChatbotSequenceController::class, 'update'])->whereNumber('id')->middleware('throttle:60,1,chatbot-sequences-save')->name('sequences.update');
    Route::get('/sequences/{id}/subscribers', [\App\Http\Controllers\ChatbotSequenceController::class, 'subscribers'])->whereNumber('id')->middleware('throttle:120,1,chatbot-sequences-subs')->name('sequences.subscribers');
    Route::post('/customer-fields', [\App\Http\Controllers\ChatbotTabsController::class, 'customerFields'])->middleware('throttle:60,1,chatbot-customer-fields')->name('customer-fields');
    Route::get('/replies', [\App\Http\Controllers\ChatbotTabsController::class, 'replies'])->name('replies');
    Route::get('/replies/data', [\App\Http\Controllers\ChatbotTabsController::class, 'repliesData'])->middleware('throttle:60,1,chatbot-replies')->name('replies.data');
    Route::get('/replies/{id}', [\App\Http\Controllers\ChatbotTabsController::class, 'reply'])->whereNumber('id')->name('replies.show');
    Route::get('/results', [\App\Http\Controllers\ChatbotResultsController::class, 'index'])->middleware('throttle:60,1,chatbot-results')->name('results');
    Route::get('/results.json', [\App\Http\Controllers\ChatbotResultsController::class, 'json'])->middleware('throttle:60,1,chatbot-results-json')->name('results.json');
    Route::get('/health', [\App\Http\Controllers\ChatbotHealthController::class, 'index'])->middleware('throttle:60,1,chatbot-health')->name('health');
    Route::post('/health/thresholds', [\App\Http\Controllers\ChatbotHealthController::class, 'saveThresholds'])->middleware('throttle:30,1,chatbot-health-thresholds')->name('health.thresholds');
    Route::post('/health/attachments', [\App\Http\Controllers\ChatbotHealthController::class, 'saveAttachments'])->middleware('throttle:30,1,chatbot-health-attachments')->name('health.attachments');
    // Spec 324: the gateway failover rules (GatewayFailover): every error class and the numbers; saving is the CEO's.
    Route::get('/failover', [\App\Http\Controllers\ChatbotFailoverController::class, 'index'])->middleware('throttle:60,1,chatbot-failover')->name('failover');
    Route::post('/failover', [\App\Http\Controllers\ChatbotFailoverController::class, 'save'])->middleware('throttle:30,1,chatbot-failover-save')->name('failover.save');
    Route::get('/speed', [\App\Http\Controllers\ChatbotSpeedController::class, 'index'])->middleware('throttle:60,1,chatbot-speed')->name('speed');
    // Ang Sequences ng Speed, binubuksan ng page pagkatapos nitong lumabas: dalawang tawag kada bukas (ang section, saka ang chart).
    Route::get('/speed/sequences', [\App\Http\Controllers\ChatbotSpeedController::class, 'sequences'])->middleware('throttle:120,1,chatbot-speed-sequences')->name('speed.sequences');
    // Ang listahan ng Not sent ng Speed (binubuksan kapag binuksan ang kahon nito), mula sa cache ng page.
    Route::get('/speed/not-sent', [\App\Http\Controllers\ChatbotSpeedController::class, 'notSent'])->middleware('throttle:60,1,chatbot-speed-not-sent')->name('speed.not-sent');
    // Spec 325: ang Missed replies ng Speed: ang preview, ang padala (queued job), ang Stop at ang progress; access gaya ng Speed.
    Route::get('/speed/missed', [\App\Http\Controllers\ChatbotMissedRepliesController::class, 'index'])->middleware('throttle:30,1,chatbot-speed-missed')->name('speed.missed');
    Route::get('/speed/missed/preview', [\App\Http\Controllers\ChatbotMissedRepliesController::class, 'previewJson'])->middleware('throttle:30,1,chatbot-speed-missed-preview')->name('speed.missed.preview');
    Route::post('/speed/missed/send', [\App\Http\Controllers\ChatbotMissedRepliesController::class, 'send'])->middleware('throttle:10,1,chatbot-speed-missed-send')->name('speed.missed.send');
    Route::post('/speed/missed/stop', [\App\Http\Controllers\ChatbotMissedRepliesController::class, 'stop'])->middleware('throttle:10,1,chatbot-speed-missed-stop')->name('speed.missed.stop');
    Route::get('/speed/missed/progress', [\App\Http\Controllers\ChatbotMissedRepliesController::class, 'progress'])->middleware('throttle:120,1,chatbot-speed-missed-progress')->name('speed.missed.progress');
    // Live: ang mapa ng ginagawa ng bot ngayon; ang feed ay pino-poll kada 5 segundo ng bawat bukas na tab.
    Route::get('/live', [\App\Http\Controllers\ChatbotLiveController::class, 'index'])->middleware('throttle:60,1,chatbot-live')->name('live');
    Route::get('/live/feed', [\App\Http\Controllers\ChatbotLiveController::class, 'feed'])->middleware('throttle:120,1,chatbot-live-feed')->name('live.feed');
    Route::get('/test', [\App\Http\Controllers\ChatbotTabsController::class, 'test'])->name('test');
    Route::post('/test/send', [\App\Http\Controllers\ChatbotTabsController::class, 'testSend'])->middleware('throttle:30,1,chatbot-test')->name('test.send');
    Route::post('/test/reset', [\App\Http\Controllers\ChatbotTabsController::class, 'testReset'])->middleware('throttle:30,1,chatbot-test')->name('test.reset');
    Route::post('/test/skip', [\App\Http\Controllers\ChatbotTabsController::class, 'testSkip'])->middleware('throttle:60,1,chatbot-test-skip')->name('test.skip');

    // Spec 421: the list of pages and one page's editor; the old grid is "Table view" (/pages/table). The screens read
    // and write through /pages-api/{action} (PageSettingsApi, the same actions the bot calls through the identity API).
    Route::get('/pages', [\App\Http\Controllers\ChatbotPagesController::class, 'list'])->name('pages.index');
    Route::get('/pages/table', [\App\Http\Controllers\ChatbotController::class, 'index'])->name('pages.table');
    Route::get('/pages/{page}', [\App\Http\Controllers\ChatbotPagesController::class, 'editor'])->where('page', '[^/]{1,255}')->name('pages.editor');
    Route::match(['GET', 'POST'], '/pages-api/{action}', [\App\Http\Controllers\ChatbotPagesController::class, 'api'])->where('action', '[a-z-]{1,30}')
        ->middleware('throttle:240,1,chatbot-pages-api')->name('pages.api');
    Route::get('/data', [\App\Http\Controllers\ChatbotController::class, 'data'])->name('data');
    Route::get('/data/extra', [\App\Http\Controllers\ChatbotController::class, 'extra'])->middleware('throttle:240,1,chatbot-data-extra')->name('data.extra');
    Route::post('/cell', [\App\Http\Controllers\ChatbotController::class, 'cell'])->middleware('throttle:120,1,chatbot-cell')->name('cell');
    Route::post('/cells', [\App\Http\Controllers\ChatbotController::class, 'cells'])->middleware('throttle:30,1,chatbot-cells')->name('cells');
    Route::post('/paste-map', [\App\Http\Controllers\ChatbotController::class, 'pasteMap'])->middleware('throttle:30,1,chatbot-paste-map')->name('paste-map');
    Route::post('/column', [\App\Http\Controllers\ChatbotController::class, 'column'])->middleware('throttle:30,1,chatbot-column')->name('column');
    Route::post('/active', [\App\Http\Controllers\ChatbotController::class, 'active'])->middleware('throttle:30,1,chatbot-active')->name('active');
    Route::post('/provider', [\App\Http\Controllers\ChatbotController::class, 'provider'])->middleware('throttle:30,1,chatbot-provider')->name('provider');
    // Spec 377: Re-analyse of the Promo (AI) column (CEO only; queued).
    Route::post('/promo', [\App\Http\Controllers\ChatbotController::class, 'promo'])->middleware('throttle:10,1,chatbot-promo')->name('promo');
    Route::post('/problems/ack', [\App\Http\Controllers\ChatbotProblemAckController::class, 'store'])->middleware('throttle:60,1,chatbot-problem-ack')->name('problems.ack');
    Route::post('/problems/ack-all', [\App\Http\Controllers\ChatbotProblemAckController::class, 'storeAll'])->middleware('throttle:10,1,chatbot-problem-ack-all')->name('problems.ack-all');
    // Aling gateway (forbeast / incepxionbot) ang sumasagot kapag gateway ang provider ng page.
    Route::post('/gateway', [\App\Http\Controllers\ChatbotController::class, 'gateway'])->middleware('throttle:30,1,chatbot-gateway')->name('gateway');
    // Aling address ng forbeast gateway (GATEWAY_URL o isa sa GATEWAY_URLS) ang tinatawag para sa page.
    Route::post('/gateway-app', [\App\Http\Controllers\ChatbotController::class, 'gatewayApp'])->middleware('throttle:30,1,chatbot-gateway-app')->name('gateway-app');
    // Aling AI ang sumasagot kada page at ang site default, at ang paghahambing ng mga AI ng isang page.
    Route::post('/ai', [\App\Http\Controllers\ChatbotAiController::class, 'save'])->middleware('throttle:30,1,chatbot-ai')->name('ai');
    Route::post('/ai/site', [\App\Http\Controllers\ChatbotAiController::class, 'site'])->middleware('throttle:30,1,chatbot-ai-site')->name('ai.site');
    // Ang pool ng AI key ng kumpanya (spec 210): access gaya ng AI default ng site; ang Test ay totoong tawag, kaya mas mahigpit.
    Route::get('/ai-keys', [\App\Http\Controllers\ChatbotAiKeyController::class, 'index'])->name('ai-keys');
    Route::get('/ai-keys/data', [\App\Http\Controllers\ChatbotAiKeyController::class, 'data'])->middleware('throttle:60,1,chatbot-ai-keys')->name('ai-keys.data');
    Route::post('/ai-keys', [\App\Http\Controllers\ChatbotAiKeyController::class, 'store'])->middleware('throttle:20,1,chatbot-ai-keys-save')->name('ai-keys.store');
    Route::post('/ai-keys/{id}/test', [\App\Http\Controllers\ChatbotAiKeyController::class, 'test'])->middleware('throttle:10,1,chatbot-ai-keys-test')->name('ai-keys.test');
    Route::post('/ai-keys/{id}/enabled', [\App\Http\Controllers\ChatbotAiKeyController::class, 'enabled'])->middleware('throttle:30,1,chatbot-ai-keys-save')->name('ai-keys.enabled');
    Route::post('/ai-keys/{id}/label', [\App\Http\Controllers\ChatbotAiKeyController::class, 'label'])->middleware('throttle:30,1,chatbot-ai-keys-save')->name('ai-keys.label');
    Route::delete('/ai-keys/{id}', [\App\Http\Controllers\ChatbotAiKeyController::class, 'destroy'])->middleware('throttle:30,1,chatbot-ai-keys-save')->name('ai-keys.destroy');
    // Ang mga destination ng Webhook step ng flow (spec 321): CEO lang, gaya ng AI keys (may key at palabas na data ng customer).
    Route::get('/webhooks', [\App\Http\Controllers\ChatbotWebhookController::class, 'index'])->name('webhooks');
    Route::post('/webhooks', [\App\Http\Controllers\ChatbotWebhookController::class, 'store'])->middleware('throttle:20,1,chatbot-webhooks-save')->name('webhooks.store');
    Route::post('/webhooks/{id}', [\App\Http\Controllers\ChatbotWebhookController::class, 'update'])->middleware('throttle:30,1,chatbot-webhooks-save')->name('webhooks.update');
    Route::delete('/webhooks/{id}', [\App\Http\Controllers\ChatbotWebhookController::class, 'destroy'])->middleware('throttle:30,1,chatbot-webhooks-save')->name('webhooks.destroy');
    // Spec 355: the table steps' settings (our tables and columns, the sources, the trusted API hosts): CEO only, like Webhooks.
    Route::get('/table-steps', [\App\Http\Controllers\ChatbotTableStepsController::class, 'index'])->name('table-steps');
    Route::post('/table-steps/tables', [\App\Http\Controllers\ChatbotTableStepsController::class, 'saveTable'])->middleware('throttle:30,1,chatbot-table-steps-save')->name('table-steps.tables');
    Route::post('/table-steps/hosts', [\App\Http\Controllers\ChatbotTableStepsController::class, 'saveHosts'])->middleware('throttle:30,1,chatbot-table-steps-save')->name('table-steps.hosts');
    Route::post('/table-steps/sources', [\App\Http\Controllers\ChatbotTableStepsController::class, 'store'])->middleware('throttle:20,1,chatbot-table-steps-save')->name('table-steps.store');
    Route::post('/table-steps/sources/{id}', [\App\Http\Controllers\ChatbotTableStepsController::class, 'update'])->middleware('throttle:30,1,chatbot-table-steps-save')->name('table-steps.update');
    Route::delete('/table-steps/sources/{id}', [\App\Http\Controllers\ChatbotTableStepsController::class, 'destroy'])->middleware('throttle:30,1,chatbot-table-steps-save')->name('table-steps.destroy');
    // The step form's column list of a source (editor access): names only.
    Route::get('/table-sources/{id}/columns', [\App\Http\Controllers\ChatbotTableStepsController::class, 'columns'])->middleware('throttle:60,1,chatbot-table-sources')->name('table-sources.columns');
    // Botcake Accounts (spec 272): access by the page's own nav link (NavAccess, checked in the controller). Every action
    // that calls Botcake is limited to 10 a minute per user; Remove to 30.
    Route::get('/botcake-accounts', [\App\Http\Controllers\BotcakeAccountController::class, 'index'])->name('botcake-accounts.index');
    Route::post('/botcake-accounts', [\App\Http\Controllers\BotcakeAccountController::class, 'store'])->middleware('throttle:10,1,chatbot-botcake-accounts')->name('botcake-accounts.store');
    Route::get('/botcake-accounts/{id}/pages', [\App\Http\Controllers\BotcakeAccountController::class, 'pages'])->middleware('throttle:10,1,chatbot-botcake-accounts')->name('botcake-accounts.pages');
    Route::post('/botcake-accounts/{id}/update-tokens', [\App\Http\Controllers\BotcakeAccountController::class, 'updateTokens'])->middleware('throttle:10,1,chatbot-botcake-accounts')->name('botcake-accounts.update-tokens');
    Route::post('/botcake-accounts/{id}/remove', [\App\Http\Controllers\BotcakeAccountController::class, 'destroy'])->middleware('throttle:30,1,chatbot-botcake-accounts-remove')->name('botcake-accounts.remove');
    Route::get('/ai/compare', [\App\Http\Controllers\ChatbotAiController::class, 'compare'])->middleware('throttle:60,1,chatbot-ai-compare')->name('ai.compare');
    Route::post('/forbeast-token', [\App\Http\Controllers\ChatbotController::class, 'forbeastToken'])->middleware('throttle:30,1,chatbot-forbeast-token')->name('forbeast-token');
    Route::get('/connections', [\App\Http\Controllers\ChatbotController::class, 'connections'])->middleware('throttle:120,1,chatbot-connections')->name('connections');
    Route::post('/connections/{provider}', [\App\Http\Controllers\ChatbotController::class, 'connections'])->whereIn('provider', ['botcake', 'forbeast', 'chat-block', 'botcake-test', 'forbeast-test', 'forbeast-clear', 'botcake-clear', 'incepxionbot', 'incepxionbot-test', 'incepxionbot-clear'])->middleware('throttle:30,1,chatbot-connections-save')->name('connections.save');
    // Spec 354: "Get a new token from incepxionbot" ng Connections (CEO lang, sinusuri sa controller).
    Route::post('/new-token', [\App\Http\Controllers\ChatbotController::class, 'newToken'])->middleware('throttle:10,1,chatbot-new-token')->name('new-token');
    Route::post('/pages', [\App\Http\Controllers\ChatbotController::class, 'addPage'])->middleware('throttle:20,1,chatbot-pages')->name('pages');
    // Owners: kung aling site ang may-ari ng bawat page (Forbeast), at ang take at paglipat. CEO at marketing (take lang),
    // sinusuri sa controller; 10 sulat kada minuto.
    Route::get('/owners', [\App\Http\Controllers\ChatbotOwnersController::class, 'index'])->middleware('throttle:60,1,chatbot-owners')->name('owners');
    Route::post('/owners/{action}', [\App\Http\Controllers\ChatbotOwnersController::class, 'act'])->whereIn('action', ['take', 'move', 'ask', 'accept', 'decline', 'cancel'])
        ->middleware('throttle:10,1,chatbot-owners-act')->name('owners.act');
    // Check, Preview, History, Restore at Changes ng /chatbot/pages (access gaya ng page; Restore gaya ng isang cell).
    Route::get('/check', [\App\Http\Controllers\ChatbotController::class, 'check'])->middleware('throttle:240,1,chatbot-check')->name('check');
    Route::post('/check', [\App\Http\Controllers\ChatbotController::class, 'check'])->middleware('throttle:30,1,chatbot-check-again')->name('check.again');
    Route::get('/preview', [\App\Http\Controllers\ChatbotController::class, 'preview'])->middleware('throttle:60,1,chatbot-preview')->name('preview');
    Route::get('/history', [\App\Http\Controllers\ChatbotController::class, 'history'])->middleware('throttle:120,1,chatbot-history')->name('history');
    Route::post('/restore', [\App\Http\Controllers\ChatbotController::class, 'restore'])->middleware('throttle:30,1,chatbot-restore')->name('restore');
    Route::get('/changes', [\App\Http\Controllers\ChatbotController::class, 'changes'])->middleware('throttle:60,1,chatbot-changes')->name('changes');
    // Ad groups ng isang page (sa Edit ng page): access at throttle gaya ng page values (cells, history, restore).
    Route::get('/ad-groups', [\App\Http\Controllers\ChatbotAdGroupController::class, 'index'])->middleware('throttle:120,1,chatbot-ad-groups')->name('ad-groups');
    Route::post('/ad-groups', [\App\Http\Controllers\ChatbotAdGroupController::class, 'save'])->middleware('throttle:30,1,chatbot-ad-groups-save')->name('ad-groups.save');
    Route::post('/ad-groups/add', [\App\Http\Controllers\ChatbotAdGroupController::class, 'add'])->middleware('throttle:30,1,chatbot-ad-groups-save')->name('ad-groups.add');
    Route::post('/ad-groups/delete', [\App\Http\Controllers\ChatbotAdGroupController::class, 'delete'])->middleware('throttle:30,1,chatbot-ad-groups-save')->name('ad-groups.delete');
    Route::get('/ad-groups/history', [\App\Http\Controllers\ChatbotAdGroupController::class, 'history'])->middleware('throttle:120,1,chatbot-history')->name('ad-groups.history');
    Route::post('/ad-groups/restore', [\App\Http\Controllers\ChatbotAdGroupController::class, 'restore'])->middleware('throttle:30,1,chatbot-restore')->name('ad-groups.restore');
    // Page-based o Ad-based ang reply values ng page (ang row ng page sa /chatbot/pages).
    Route::post('/ad-groups/mode', [\App\Http\Controllers\ChatbotAdGroupController::class, 'mode'])->middleware('throttle:30,1,chatbot-ad-groups-save')->name('ad-groups.mode');
    // Ang cell ng isang group at ang pag-alis ng isang ad ID, sa row ng page.
    Route::post('/ad-groups/value', [\App\Http\Controllers\ChatbotAdGroupController::class, 'value'])->middleware('throttle:30,1,chatbot-ad-groups-save')->name('ad-groups.value');
    Route::post('/ad-groups/remove-ad', [\App\Http\Controllers\ChatbotAdGroupController::class, 'removeAd'])->middleware('throttle:30,1,chatbot-ad-groups-save')->name('ad-groups.remove-ad');
    // Ang preview ng isang ad ng page (video o larawan, headline at body) mula sa naka-save na creative; walang tawag sa Meta.
    Route::get('/ad-groups/ad', [\App\Http\Controllers\ChatbotAdGroupController::class, 'ad'])->middleware('throttle:120,1,chatbot-ad-groups')->name('ad-groups.ad');
});

// Settings kada page (Page | Provider | Key | Value), bahagi ng Chatblast app. Access ayon sa /owner/nav-settings
// (NavAccess, sa controller): 404 sa iba.
Route::middleware(['web', 'auth', 'allowed_ip'])->prefix('chatblast/page-settings')->name('page-settings.')->group(function () {
    Route::get('/', [PageSettingController::class, 'index'])->name('index');
    Route::post('/', [PageSettingController::class, 'store'])->name('store');
    Route::get('/grid', [PageSettingController::class, 'grid'])->name('grid');
    Route::get('/customer-counts', [PageSettingController::class, 'customerCounts'])->middleware('throttle:60,1,page-settings-customer-counts')->name('customer-counts');
    Route::get('/values', [PageSettingController::class, 'values'])->middleware('throttle:120,1,page-settings-values')->name('values');
    Route::post('/cell', [PageSettingController::class, 'saveCell'])->middleware('throttle:120,1')->name('cell');
    Route::post('/setup', [PageSettingController::class, 'saveSetup'])->middleware('throttle:10,1,page-settings-setup')->name('setup');
    Route::post('/setup/check-all', [PageSettingController::class, 'checkAll'])->middleware('throttle:10,1,page-settings-setup')->name('setup.check-all');
    Route::get('/setup/progress', [PageSettingController::class, 'setupProgress'])->name('setup.progress');
    // Spec 359: the send_flow tries on the pages_utility_messaging refusal (CEO saves).
    Route::post('/utility-tries', [PageSettingController::class, 'saveUtilityTries'])->middleware('throttle:10,1,page-settings-utility-tries')->name('utility-tries');
    Route::get('/history', [PageSettingController::class, 'history'])->name('history');
    // Spec 368c merge (item 7): the company's order and ad page names with no active page id; mark a name as an order channel.
    Route::get('/without-page-id', [\App\Http\Controllers\PagesWithoutPageIdController::class, 'index'])->name('without-page-id');
    Route::post('/without-page-id/channels', [\App\Http\Controllers\PagesWithoutPageIdController::class, 'saveChannels'])->middleware('throttle:20,1')->name('without-page-id.channels');
    Route::post('/without-page-id/channel', [\App\Http\Controllers\PagesWithoutPageIdController::class, 'markChannel'])->middleware('throttle:30,1')->name('without-page-id.channel');
    Route::get('/page-check', [PageSettingController::class, 'pageCheck'])->middleware('throttle:30,1')->name('page-check');
    // Spec 274: the SEND IMAGE setup check of one page (Check again).
    Route::post('/image-check', [PageSettingController::class, 'imageCheck'])->middleware('throttle:20,1,page-settings-image-check')->name('image-check');
    Route::post('/{id}/deactivate', [PageSettingController::class, 'deactivate'])->whereNumber('id')->name('deactivate');
    Route::post('/test-token', [PageSettingController::class, 'testToken'])->middleware('throttle:20,1,page-settings-test-token')->name('test-token');
    Route::post('/test-token/one', [PageSettingController::class, 'testTokenJson'])->middleware('throttle:120,1,page-settings-test-one')->name('test-token-one');
    Route::post('/forbeast-test', [PageSettingController::class, 'forbeastTest'])->middleware('throttle:30,1,page-settings-forbeast-test')->name('forbeast-test');
    Route::post('/sync', [PageSettingController::class, 'sync'])->middleware('throttle:10,1,page-settings-sync')->name('sync');
    Route::post('/send-test', [PageSettingController::class, 'sendTest'])->middleware('throttle:20,1,page-settings-send-test')->name('send-test');
    Route::post('/mark-tested', [PageSettingController::class, 'markTested'])->middleware('throttle:20,1,page-settings-mark-tested')->name('mark-tested');
    Route::post('/sync-all', [PageSettingController::class, 'syncAll'])->middleware('throttle:10,1,page-settings-sync-all')->name('sync-all');
    Route::post('/sync-all/{action}', [PageSettingController::class, 'syncAllControl'])->whereIn('action', ['pause', 'resume', 'stop'])->middleware('throttle:30,1,page-settings-sync-all-control')->name('sync-all.control');
    Route::get('/customers', [BotcakeCustomersController::class, 'index'])->name('customers');
    Route::get('/psid-coverage', [PsidCoverageController::class, 'index'])->name('psid-coverage');
    Route::get('/psid-coverage/orders', [PsidCoverageController::class, 'orders'])->name('psid-coverage.orders');
});

// Ang lumang /page-settings (bookmarks, links ng staff): 301 sa parehong path sa ilalim ng /chatblast, kasama ang query.
// GET lang; ang mga POST at JSON ay lumipat kasama ng mga tumatawag (route() lahat). Ang raw path (naka-encode pa) ang
// dinadala, hindi ang decoded na {rest}: ang %2F, %3F at %0D%0A ay nananatiling encoded sa Location.
Route::get('/page-settings/{rest?}', function (\Illuminate\Http\Request $request) {
    $query = $request->getQueryString();
    return redirect('/chatblast' . $request->getPathInfo() . ($query ? '?' . $query : ''), 301);
})->where('rest', '.*')->name('page-settings.legacy');

Route::prefix('botcake/psid')->group(function () {

    // ===== SETTINGS =====
    Route::get('/settings', [BotcakePsidGsheetController::class, 'settings'])
        ->name('botcake.psid.settings');

    Route::post('/settings', [BotcakePsidGsheetController::class, 'storeSetting'])
        ->name('botcake.psid.settings.store');

    Route::post('/settings/{id}', [BotcakePsidGsheetController::class, 'update'])
        ->name('botcake.psid.settings.update');

    // NOTE: If you want to keep DELETE method, keep this.
    // Make sure your form uses method spoofing: @method('DELETE')
    Route::delete('/settings/{id}', [BotcakePsidGsheetController::class, 'deleteSetting'])
        ->name('botcake.psid.settings.delete');


    // ===== IMPORT UI =====
    Route::get('/import', [BotcakePsidGsheetController::class, 'showImport'])
        ->name('botcake.psid.import');

    // POST /botcake/psid/import (start job)
    Route::post('/import', [BotcakePsidGsheetController::class, 'import'])
        ->name('botcake.psid.import.run');

    // ✅ ADD THIS: Live status polling endpoint (UI will call this)
    Route::get('/import/status/{runId}', [BotcakePsidGsheetController::class, 'status'])
        ->name('botcake.psid.import.status');
});



Route::get('/pancake/retrieve2', [PancakeRetrieve2Controller::class, 'index']);
Route::get('/pancake/retrieve2/export', [PancakeRetrieve2Controller::class, 'export'])
    ->name('pancake.retrieve2.export');

Route::get('/pancake/retrieve-orders', [RetrieveOrdersController::class, 'index'])
    ->name('pancake.retrieve-orders.index');

Route::post('/pancake/retrieve-orders/check', [RetrieveOrdersController::class, 'check'])
    ->name('pancake.retrieve-orders.check');
Route::get('/pancake/conversations', [PancakeConversationController::class, 'index'])
        ->name('pancake.conversations');

    Route::post('/pancake/conversations/upload', [PancakeConversationController::class, 'store'])
        ->name('pancake.conversations.store');

    Route::get('/pancake/conversations/status', [PancakeConversationController::class, 'status'])
        ->name('pancake.conversations.status');



    Route::get('/pancake/page-id-mapping', [PancakePageIdMappingController::class, 'index'])
    ->name('pancake.page_id_mapping.index');

Route::post('/pancake/page-id-mapping', [PancakePageIdMappingController::class, 'store'])
    ->name('pancake.page_id_mapping.store');

Route::put('/pancake/page-id-mapping/{id}', [PancakePageIdMappingController::class, 'update'])
    ->name('pancake.page_id_mapping.update');

Route::delete('/pancake/page-id-mapping/{id}', [PancakePageIdMappingController::class, 'destroy'])
    ->name('pancake.page_id_mapping.destroy');

    Route::get('/pancake/index', [PancakeConversationIndexController::class, 'index'])
    ->name('pancake.index');



Route::get('/ads_manager/ad_account', [AdAccountController::class, 'index'])
    ->name('ad_accounts.index');

Route::get('/ads_manager/ad_account/{ad_account_id}', [AdAccountController::class, 'index'])
    ->name('ad_accounts.edit');

Route::post('/ads_manager/ad_account', [AdAccountController::class, 'store'])
    ->name('ad_accounts.store');

Route::delete('/ads_manager/ad_account/{ad_account_id}', [AdAccountController::class, 'destroy'])
    ->name('ad_accounts.destroy');

// Card statement vs Meta ad payments — CEO lang (sa controller, 404 sa iba).
Route::middleware(['web', 'auth', 'allowed_ip'])->prefix('ads_manager/payment/reconcile')->name('ads_payment.reconcile.')->group(function () {
    Route::get('/', [\App\Http\Controllers\CardReconcileController::class, 'index'])->name('index');
    Route::post('/', [\App\Http\Controllers\CardReconcileController::class, 'store'])->name('store');
    Route::get('/{statement}', [\App\Http\Controllers\CardReconcileController::class, 'show'])->whereNumber('statement')->name('show');
    Route::post('/{statement}/match', [\App\Http\Controllers\CardReconcileController::class, 'match'])->whereNumber('statement')->name('match');
});

Route::get('/ads_manager/payment/upload', [PaymentActivityController::class, 'create'])
    ->name('ads_payment.upload');

Route::post('/ads_manager/payment/upload', [PaymentActivityController::class, 'store'])
    ->name('ads_payment.upload.store');

// View-only (simple table of saved rows)
Route::get('/ads_manager/payment/records', [PaymentActivityController::class, 'records'])
    ->name('ads_payment.records.index');

    Route::delete('/ads_manager/payment/records', [PaymentActivityController::class, 'destroyAll'])
    ->name('ads_payment.records.delete_all');
Route::post('/ads_manager/payment/records/update-remarks', [PaymentActivityController::class, 'updateRemarks'])
    ->name('ads_payment.records.update_remarks');

Route::post('/ads_manager/payment/records/destroy', [PaymentActivityController::class, 'destroy'])
    ->name('ads_payment.records.destroy');





Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::post('/profile', [ProfileController::class, 'update'])->name('profile.update');

Route::get('/jnt/remittance', [JntRemittanceController::class, 'index'])
    ->name('jnt.remittance');

// JNT Config hub — consolidates all JNT config screens into one nav entry.
Route::get('/jnt/config', [\App\Http\Controllers\JntConfigHubController::class, 'index'])->name('jnt.config');

// JNT Accounts & Page Mapping. Amendment 462-1: Owner, CEO and the roles with the screen's nav link visible (403 for the rest).
Route::middleware(\App\Http\Middleware\NavAccessOnly::class . ':/jnt/accounts')->group(function () {
Route::get('/jnt/accounts', [JntAccountController::class, 'index'])->name('jnt.accounts.index');
Route::post('/jnt/accounts', [JntAccountController::class, 'store'])->name('jnt.accounts.store');
Route::post('/jnt/settings', [JntAccountController::class, 'saveSettings'])->name('jnt.settings.save');
Route::put('/jnt/accounts/{account}', [JntAccountController::class, 'update'])->name('jnt.accounts.update');
Route::delete('/jnt/accounts/{account}', [JntAccountController::class, 'destroy'])->name('jnt.accounts.destroy');
});
Route::middleware(\App\Http\Middleware\NavAccessOnly::class . ':/jnt/accounts,/jnt/accounts/mapping')->group(function () {
Route::get('/jnt/accounts/mapping', [JntAccountController::class, 'mapping'])->name('jnt.accounts.mapping');
Route::post('/jnt/accounts/mapping', [JntAccountController::class, 'saveMapping'])->name('jnt.accounts.mapping.save');
});

// Fee Settings CRUD. Amendment 462-1: Owner, CEO and the roles with its nav link visible (403 for the rest).
Route::middleware(\App\Http\Middleware\NavAccessOnly::class . ':/jnt/fee-settings')->group(function () {
Route::get('/jnt/fee-settings', [FeeSettingController::class, 'index'])->name('fee-settings.index');
Route::post('/jnt/fee-settings', [FeeSettingController::class, 'store'])->name('fee-settings.store');
Route::put('/jnt/fee-settings/{fee_setting}', [FeeSettingController::class, 'update'])->name('fee-settings.update');
Route::delete('/jnt/fee-settings/{fee_setting}', [FeeSettingController::class, 'destroy'])->name('fee-settings.destroy');
});
Route::get('/jnt/shipped', [\App\Http\Controllers\JntShippedController::class, 'index'])->name('jnt.shipped');

// Sales Declaration
Route::get('/jnt/sales-declaration', [SalesDeclarationController::class, 'index'])->name('jnt.sales-declaration');
Route::post('/jnt/sales-declaration/generate', [SalesDeclarationController::class, 'generate'])->name('jnt.sales-declaration.generate');
Route::post('/jnt/sales-declaration/filter', [SalesDeclarationController::class, 'filterOptions'])->name('jnt.sales-declaration.filter');
Route::get('/jnt/sales-declaration/export', [SalesDeclarationController::class, 'export'])->name('jnt.sales-declaration.export');
Route::prefix('jnt/return')->group(function () {
    Route::get('scanned', [JntReturnScannedController::class, 'index'])->name('jnt.return.scanned');
    Route::post('scanned/upload', [JntReturnScannedController::class, 'upload'])->name('jnt.return.scanned.upload');
    Route::delete('scanned/{id}', [JntReturnScannedController::class, 'destroy'])->name('jnt.return.scanned.delete');
});
Route::get('/jnt/return/reconciliation', [JntReturnReconciliationController::class, 'index'])
    ->name('jnt.return.reconciliation');

Route::get('/jnt/return/inventory', [JntReturnInventoryController::class, 'index'])
        ->name('jnt.return.inventory');

    
   Route::get('/jnt/sender-name', [PageSenderMappingController::class, 'index']);
Route::post('/jnt/sender-name', [PageSenderMappingController::class, 'save']);
Route::post('/jnt/sender-name/settings', [PageSenderMappingController::class, 'saveSetting']);
Route::post('/jnt/sender-name/delete/{id}', [\App\Http\Controllers\PageSenderMappingController::class, 'delete']);

Route::get('/jnt/item-sender-name', [\App\Http\Controllers\PageItemSenderMappingController::class, 'index']);
Route::post('/jnt/item-sender-name/save', [\App\Http\Controllers\PageItemSenderMappingController::class, 'save']);
Route::post('/jnt/item-sender-name/delete/{id}', [\App\Http\Controllers\PageItemSenderMappingController::class, 'delete']);

Route::get('/jnt/item-types',              [\App\Http\Controllers\ItemTypeMappingController::class, 'index']);
Route::get('/jnt/item-types/grouped',      [\App\Http\Controllers\ItemTypeMappingController::class, 'grouped'])->name('jnt.item-types.grouped');
Route::get('/jnt/item-types/inline',       [\App\Http\Controllers\ItemTypeMappingController::class, 'inline']);
Route::post('/jnt/item-types/save',        [\App\Http\Controllers\ItemTypeMappingController::class, 'save']);
Route::post('/jnt/item-types/save-one',    [\App\Http\Controllers\ItemTypeMappingController::class, 'saveOne']);
Route::post('/jnt/item-types/delete/{id}', [\App\Http\Controllers\ItemTypeMappingController::class, 'delete']);
Route::get('/jnt/checker', [JntCheckerController::class, 'index'])->name('jnt.checker');
Route::post('/jnt/checker/upload', [JntCheckerController::class, 'upload'])->name('jnt.checker.upload');
Route::get('/jnt/checker/upload', fn () => redirect()->route('jnt.checker'));
// Estado ng isang upload/update run para sa polling ng page (spec 283): cache read lang.
Route::get('/jnt/checker/status/{run}', [JntCheckerController::class, 'status'])->name('jnt.checker.status');
Route::post('/jnt/checker/update', [\App\Http\Controllers\JntCheckerController::class, 'update'])
    ->name('jnt.checker.update');
Route::get('/jnt/waybills/sender-name', [SenderNameController::class, 'index'])
    ->name('jnt.waybills.sender_name');



Route::get('/jnt/stickers', [JntStickerController::class, 'index'])->name('jnt.stickers');

// AJAX: get DB waybills for date
Route::post('/jnt/stickers/db', [JntStickerController::class, 'dbWaybills'])->name('jnt.stickers.db');

// Commit flow (chunked uploads)
Route::post('/jnt/stickers/commit/init', [JntStickerController::class, 'commitInit'])->name('jnt.stickers.commit.init');
Route::post('/jnt/stickers/commit/upload', [JntStickerController::class, 'commitUploadChunk'])->name('jnt.stickers.commit.upload');
Route::post('/jnt/stickers/commit/finalize', [JntStickerController::class, 'commitFinalize'])->name('jnt.stickers.commit.finalize');
// ✅ COMMIT status + download (for auto-poll + downloadable outputs)
Route::get('/jnt/stickers/commit/status', [JntStickerController::class, 'commitStatus'])
    ->name('jnt.stickers.commit.status');

Route::get('/jnt/stickers/commit/download', [JntStickerController::class, 'commitDownload'])
    ->name('jnt.stickers.commit.download');
   



   Route::prefix('jnt')->group(function () {

    Route::get('/segregate-stickers', [JntStickerSegregatorController::class, 'show'])
        ->name('jnt.stickers.form');

    Route::post('/segregate-stickers', [JntStickerSegregatorController::class, 'submit'])
        ->name('jnt.stickers.submit');

    Route::get('/segregate-stickers/{runId}', [JntStickerSegregatorController::class, 'status'])
        ->where('runId', '[A-Za-z0-9\-_]+')
        ->name('jnt.stickers.status');

    Route::get('/segregate-stickers/{runId}/download/{file}', [JntStickerSegregatorController::class, 'download'])
        ->where([
            'runId' => '[A-Za-z0-9\-_]+',
            'file' => '[A-Za-z0-9\-\_\.]+',
        ])
        ->name('jnt.stickers.download');

    Route::get('/segregate-stickers/{runId}/download-zip', [JntStickerSegregatorController::class, 'downloadZip'])
        ->where('runId', '[A-Za-z0-9\-_]+')
        ->name('jnt.stickers.downloadZip');
});

Route::prefix('jnt/shipments')->group(function () {
    Route::get('/', [JntShipmentController::class, 'index']);
    Route::post('/create/{macroOutputId}', [JntShipmentController::class, 'createOne']);
    Route::post('/bulk-create', [JntShipmentController::class, 'bulkCreate']);
    Route::post('/track/{shipmentId}', [JntShipmentController::class, 'track']);
    Route::post('/cancel/{shipmentId}', [JntShipmentController::class, 'cancel']);
});
Route::get('jnt/orders', [\App\Http\Controllers\JntOrderUiController::class, 'index']);
Route::post('jnt/orders/batch', [\App\Http\Controllers\JntOrderUiController::class, 'createBatch']);

Route::get('jnt/orders/batch/{runId}', [\App\Http\Controllers\JntOrderUiController::class, 'showRun']);
Route::get('jnt/orders/batch/{runId}/status', [\App\Http\Controllers\JntOrderUiController::class, 'status']);
Route::post('jnt/orders/batch/{runId}/stop', [\App\Http\Controllers\JntOrderUiController::class, 'stop']);
Route::post('jnt/orders/batch/{runId}/retry-failed', [\App\Http\Controllers\JntOrderUiController::class, 'retryFailed'])->name('jnt.orders.retry-failed');
Route::post('jnt/orders/retry-by-date-page', [\App\Http\Controllers\JntOrderUiController::class, 'retryByDatePage'])->name('jnt.orders.retry-by-date-page');
Route::get('jnt/orders/debug/{shipmentId}', [\App\Http\Controllers\JntOrderUiController::class, 'debug'])
    ->whereNumber('shipmentId');
// ✅ Print one waybill (opens PDF)
Route::post('jnt/orders/print-one', [\App\Http\Controllers\JntOrderUiController::class, 'printOne'])
    ->name('jnt.orders.print_one');

// ✅ Print all waybills in a run (downloads ZIP)
Route::post('jnt/orders/batch/{runId}/print-zip', [\App\Http\Controllers\JntOrderUiController::class, 'printRunZip'])
    ->name('jnt.orders.print_run_zip');

Route::get('/jnt/waybills', [\App\Http\Controllers\JntWaybillController::class, 'index']);
Route::post('/jnt/waybills/query-one', [\App\Http\Controllers\JntWaybillController::class, 'queryOne']);
Route::get('/jnt/order-management', [JntOrderManagementController::class, 'index']);
Route::post('/jnt/order-management/query', [JntOrderManagementController::class, 'query']);

Route::get('/jnt/waybills/print', [JntWaybillPrintController::class, 'index']);
Route::post('/jnt/waybills/print-one', [JntWaybillPrintController::class, 'printOne']);


Route::post('/jnt/waybills/print-bulk', [JntWaybillPrintController::class, 'printBulk']);
Route::get('/jnt/waybills/print-bulk/run/{runId}', [JntWaybillPrintController::class, 'runPage']);
Route::get('/jnt/waybills/print-bulk/status/{runId}', [JntWaybillPrintController::class, 'statusRun']);
Route::get('/jnt/waybills/print-bulk/download/{runId}', [JntWaybillPrintController::class, 'download']);
Route::post('/jnt/waybills/print-bulk/cancel/{runId}', [JntWaybillPrintController::class, 'cancel']);


Route::get('/jnt/waybills/files', [JntWaybillFilesController::class, 'index'])
    ->name('jnt.waybills.files');

Route::get('/jnt/waybills/files/download/{runId}/{filename}', [JntWaybillFilesController::class, 'download'])
    ->whereNumber('runId')
    ->where('filename', '.*')
    ->name('jnt.waybills.files.download');

Route::delete('/jnt/waybills/files/{runId}/{filename}', [JntWaybillFilesController::class, 'destroy'])
    ->whereNumber('runId')
    ->where('filename', '.*')
    ->name('jnt.waybills.files.destroy');

Route::post('/jnt/waybills/files/destroy-old', [JntWaybillFilesController::class, 'destroyOld'])
    ->name('jnt.waybills.files.destroyOld');



Route::get('jnt/waybills/sender-address', [SenderAddressController::class, 'index'])
    ->name('jnt.sender_address.index');

Route::post('jnt/waybills/sender-address', [SenderAddressController::class, 'store'])
    ->name('jnt.sender_address.store');

Route::put('jnt/waybills/sender-address/{senderAddress}', [SenderAddressController::class, 'update'])
    ->name('jnt.sender_address.update');

Route::delete('jnt/waybills/sender-address/{senderAddress}', [SenderAddressController::class, 'destroy'])
    ->name('jnt.sender_address.destroy');


Route::get('/item/cogs', [ItemCogsController::class, 'index'])->name('item.cogs.index');
Route::get('/item/cogs/grid', [ItemCogsController::class, 'grid'])->name('item.cogs.grid');      // JSON grid for month
Route::post('/item/cogs/update', [ItemCogsController::class, 'update'])->name('item.cogs.update'); // edit one cell
Route::post('/item/cogs/delete', [ItemCogsController::class, 'delete'])->name('item.cogs.delete'); // delete one explicit cogs row → falls back to inheritance
Route::post('/item/cogs/clean-redundant', [ItemCogsController::class, 'cleanRedundant'])->name('item.cogs.clean-redundant'); // bulk-delete redundant anchors (same value as prior inheritance) sa visible month

Route::get('/owner/private', [OwnerPrivateController::class, 'index'])->name('owner.private');
// Spec 368c D9: the owner's list of rows that belong to no company (unmapped Pancake page ids and J&T senders).
Route::get('/owner/no-company', [\App\Http\Controllers\OwnerNoCompanyController::class, 'index'])->middleware(['auth', 'allowed_ip'])->name('owner.no-company');

// Order encode (spec 130): ang encode ng Likha laban sa DATABASE row ng Google Sheet. Parehong access ng /owner/private; read-only.
Route::middleware(['web', 'auth'])->get('/order-encode', [\App\Http\Controllers\OrderEncodeController::class, 'index'])->name('order-encode.index');
// Ang lahat ng page (galing sa Likha import) laban sa final na order; ang tatlong setting ng import shadow ay CEO lang.
Route::middleware(['web', 'auth'])->get('/order-encode/final', [\App\Http\Controllers\OrderEncodeFinalController::class, 'index'])->name('order-encode.final');
Route::middleware(['web', 'auth'])->post('/order-encode/import-settings', [\App\Http\Controllers\OrderEncodeFinalController::class, 'save'])->name('order-encode.import-settings');
// Spec 211: ang mga padala ng order sa Forbeast na pumalya o naka-pause, at ang "Send again". CEO lang.
Route::middleware(['web', 'auth'])->get('/order-encode/forbeast', [\App\Http\Controllers\OrderEncodeForbeastController::class, 'index'])->name('order-encode.forbeast');
Route::middleware(['web', 'auth'])->post('/order-encode/forbeast/{orderEncode}/resend', [\App\Http\Controllers\OrderEncodeForbeastController::class, 'resend'])->whereNumber('orderEncode')->name('order-encode.forbeast.resend');
// Spec 314: ang mga confirmation call ng TeleSMS (bilang kada araw, failed / gave up, Resend). CEO lang.
Route::middleware(['web', 'auth'])->get('/order-encode/telesms', [\App\Http\Controllers\OrderEncodeTelesmsController::class, 'index'])->name('order-encode.telesms');
// Spec 422: the company's switch "Send J&T waybills to TeleSMS" (CEO or Owner).
Route::middleware(['web', 'auth'])->post('/order-encode/telesms/waybills', [\App\Http\Controllers\OrderEncodeTelesmsController::class, 'waybills'])->middleware('throttle:30,1')->name('order-encode.telesms.waybills');
Route::middleware(['web', 'auth'])->post('/order-encode/telesms/{row}/resend', [\App\Http\Controllers\OrderEncodeTelesmsController::class, 'resend'])->whereNumber('row')->middleware('throttle:60,1')->name('order-encode.telesms.resend');
// Ang natutunang address ng encoder (address_notes): CEO lang. Hanapin, aprubahan, tanggihan, palitan ang sagot, bulk approve.
Route::middleware(['web', 'auth'])->get('/order-encode/notes', [\App\Http\Controllers\OrderEncodeNotesController::class, 'index'])->name('order-encode.notes');
Route::middleware(['web', 'auth'])->post('/order-encode/notes/bulk', [\App\Http\Controllers\OrderEncodeNotesController::class, 'bulk'])->name('order-encode.notes.bulk');
Route::middleware(['web', 'auth'])->post('/order-encode/notes/{note}/approve', [\App\Http\Controllers\OrderEncodeNotesController::class, 'approve'])->name('order-encode.notes.approve');
Route::middleware(['web', 'auth'])->post('/order-encode/notes/{note}/reject', [\App\Http\Controllers\OrderEncodeNotesController::class, 'reject'])->name('order-encode.notes.reject');
Route::middleware(['web', 'auth'])->post('/order-encode/notes/{note}/edit', [\App\Http\Controllers\OrderEncodeNotesController::class, 'edit'])->name('order-encode.notes.edit');
Route::get('/owner/private/data', [OwnerPrivateController::class, 'data'])->name('owner.private.data');
// Delivery status kada campaign / ad set / ad para sa expand (CEO + Marketing-OIC + Marketing, read-only).
Route::get('/owner/private/ad-delivery', [OwnerPrivateController::class, 'adDelivery'])->name('owner.private.ad-delivery');
// POST din: ang "Expand all" ay may daan-daang page, lalampas sa haba ng URL kapag GET.
Route::post('/owner/private/ad-delivery', [OwnerPrivateController::class, 'adDelivery'])->name('owner.private.ad-delivery.post');
Route::get('/owner/private/item-summary', [OwnerPrivateController::class, 'itemSummary'])->name('owner.private.item-summary');
Route::post('/owner/private/item-setting', [OwnerPrivateController::class, 'saveItemSetting'])->name('owner.private.item-setting.save');
Route::post('/owner/private/item-setting/delete', [OwnerPrivateController::class, 'deleteItemSetting'])->name('owner.private.item-setting.delete');
Route::post('/owner/private/refresh-primary-items', [OwnerPrivateController::class, 'refreshPrimaryItems'])->name('owner.private.refresh-primary-items');
Route::get('/owner/private/page-range-breakdown', [OwnerPrivateController::class, 'pageRangeBreakdown'])->name('owner.private.page-range-breakdown');
Route::get('/owner/private/breakdown', [OwnerPrivateController::class, 'breakdownPage'])->name('owner.private.breakdown');
Route::get('/owner/private/edit-logs', [OwnerPrivateController::class, 'editLogs'])->name('owner.private.edit-logs');

// Per-(page, date) Action note — CEO + Marketing-OIC + Marketing.
Route::post('/owner/private/action', [OwnerPrivateController::class, 'saveAction'])->name('owner.private.action.save');
Route::get('/owner/private/action/logs', [OwnerPrivateController::class, 'actionLogs'])->name('owner.private.action.logs');

// Claude Action + Reason ng (page, date) — CEO lang ang puwedeng mag-edit.
Route::post('/owner/private/claude-action', [OwnerPrivateController::class, 'saveClaudeAction'])->name('owner.private.claude-action.save');
// Sariling Action + Reason ng CEO (hiwalay na table) — CEO lang din.
Route::post('/owner/private/ceo-action', [OwnerPrivateController::class, 'saveCeoAction'])->name('owner.private.ceo-action.save');

// /owner/private snapshots — CEO-only frozen captures of the rendered state.
Route::get('/owner/private/snapshots',         [\App\Http\Controllers\OwnerPrivateSnapshotsController::class, 'index'])
    ->name('owner.private.snapshots.index');
Route::post('/owner/private/snapshots',        [\App\Http\Controllers\OwnerPrivateSnapshotsController::class, 'save'])
    ->name('owner.private.snapshots.save');
Route::get('/owner/private/snapshots/{id}',    [\App\Http\Controllers\OwnerPrivateSnapshotsController::class, 'show'])
    ->whereNumber('id')->name('owner.private.snapshots.show');
Route::delete('/owner/private/snapshots/{id}', [\App\Http\Controllers\OwnerPrivateSnapshotsController::class, 'destroy'])
    ->whereNumber('id')->name('owner.private.snapshots.destroy');
Route::get('/owner/private/daily', [OwnerPrivateController::class, 'daily'])->name('owner.private.daily');
Route::get('/owner/private/daily/data', [OwnerPrivateController::class, 'dailyData'])->name('owner.private.daily.data');

// Spec 379: the company's org chart (CEO and Admin of the company; spec 389: and a Manager of it; 404 for anyone else), the same data the bot edits.
Route::middleware(['auth', 'allowed_ip'])->prefix('org-chart')->controller(\App\Http\Controllers\OrgChartPageController::class)
    ->name('org-chart')->group(function () {
        Route::get('/', 'index');
        Route::post('/boxes', 'add')->name('.boxes');
        Route::patch('/boxes/{box}', 'patch')->name('.boxes.update');
        Route::delete('/boxes/{box}', 'remove')->name('.boxes.destroy');
        Route::post('/moves', 'move')->name('.moves');
        // Spec 419b: where boxes were dragged, and "Tidy up".
        Route::put('/layout', 'layout')->name('.layout');
        // Spec 389: the levels and the role map (Owner and CEO).
        Route::put('/levels', 'levels')->name('.levels');
        Route::put('/roles', 'roles')->name('.roles');
        // Spec 411 amendment 3: "Page access follows the org chart" (Owner and CEO).
        Route::put('/page-access', 'pageAccess')->name('.page-access');
        // Spec 419 amendment 3: the org chart and role history (Owner, CEO, Admin: all; a branch editor: their branch).
        Route::get('/history', 'history')->name('.history');
    });

// Users list (CEO and Admin of the company; spec 379: no password is shown) + password reset
Route::get('/owner/users', [\App\Http\Controllers\OwnerUsersController::class, 'index'])
    ->name('owner.users');
Route::post('/owner/users/{id}/password', [\App\Http\Controllers\OwnerUsersController::class, 'updatePassword'])
    ->whereNumber('id')->name('owner.users.password');
// Spec 391: edit a person (name, email, role) and set or clear their Gmail, own company only.
Route::patch('/owner/users/{id}', [\App\Http\Controllers\OwnerUsersController::class, 'update'])
    ->whereNumber('id')->middleware('throttle:60,1')->name('owner.users.update');
Route::post('/owner/users/{id}/gmail', [\App\Http\Controllers\OwnerUsersController::class, 'gmail'])
    ->whereNumber('id')->middleware('throttle:60,1')->name('owner.users.gmail');
// Amendment 391-1: the company's Facebook Pages and their bot connection state (Owner and CEO), read-only.
Route::get('/owner/integrations', [\App\Http\Controllers\IntegrationsController::class, 'index'])->name('owner.integrations');

// New staff accounts (spec 298) — CEO and Marketing - OIC only (403 for others, in the controller); role set here
Route::get('/accounts/create', [\App\Http\Controllers\AccountController::class, 'create'])->name('accounts.create');
Route::post('/accounts', [\App\Http\Controllers\AccountController::class, 'store'])
    ->middleware('throttle:30,1')->name('accounts.store');

Route::get('/summary/overall', [SummaryOverallController::class, 'index'])->name('summary.overall');
Route::get('/summary/overall/data', [SummaryOverallController::class, 'data'])->name('summary.overall.data');

Route::get('/encoder/checker_1/summary', [Checker1SummaryController::class, 'index'])
     ->name('encoder.checker1.summary');
Route::get('/encoder/checker_1/idle-summary', [App\Http\Controllers\Encoder\Checker1IdleSummaryController::class, 'index'])
     ->name('encoder.checker1.idle-summary');
Route::get('/encoder/checker_1/settings', [App\Http\Controllers\Encoder\Checker1SettingsController::class, 'index'])
     ->name('encoder.checker1.settings');
Route::post('/encoder/checker_1/settings', [App\Http\Controllers\Encoder\Checker1SettingsController::class, 'update'])
     ->name('encoder.checker1.settings.update');
Route::get('/encoder/summary', [App\Http\Controllers\MacroOutputController::class, 'summary'])->name('macro_output.summary');
// Encoding timetable (spec 265): anong oras natapos ang encoding, J&T upload at waybill kada order date. Access ayon sa nav-settings.
Route::get('/encoder/timetable', [App\Http\Controllers\Encoder\EncoderTimetableController::class, 'index'])->name('encoder.timetable');
    Route::get('/encoder/checker_1', [MacroOutputController::class, 'index'])->name('macro_output.index');
Route::post('/encoder/checker_1/update', [MacroOutputController::class, 'bulkUpdate'])->name('macro_output.bulk_update');
Route::post('/encoder/checker_1/update-field', [MacroOutputController::class, 'updateField'])->name('macro_output.update_field');
Route::post('/macro_output/validate', [MacroOutputController::class, 'validateAddresses'])->name('macro_output.validate');

// ✅ AI Checker — CHECKER_11_1 macro port (PHP). Drives the /encoder/checker_1 toolbar button.
// Batch is frontend-driven (JS loops calling run-row sequentially) — no background job.
Route::get ('/encoder/checker_1/ai-checker/count',  [\App\Http\Controllers\MacroCheckerController::class, 'count'])
    ->name('macro_checker.count');
Route::post('/encoder/checker_1/ai-checker/start',  [\App\Http\Controllers\MacroCheckerController::class, 'start'])
    ->name('macro_checker.start');
Route::post('/encoder/checker_1/ai-checker/run-row/{id}', [\App\Http\Controllers\MacroCheckerController::class, 'runRow'])
    ->whereNumber('id')
    ->name('macro_checker.run_row');
Route::get('/encoder/checker_1/ai-checker/logs', [\App\Http\Controllers\MacroCheckerController::class, 'logs'])
    ->name('macro_checker.logs');
Route::get('/encoder/checker_1/ai-checker/row-state/{id}', [\App\Http\Controllers\MacroCheckerController::class, 'rowState'])
    ->whereNumber('id')
    ->name('macro_checker.row_state');
Route::get('/encoder/checker_1/ai-checker/answers', [\App\Http\Controllers\MacroCheckerController::class, 'answers'])
    ->name('macro_checker.answers');   // CEO-only: ano ang sagot ng AI kada takbo
Route::get ('/encoder/checker_1/ai-checker/access', [\App\Http\Controllers\MacroCheckerController::class, 'accessEdit'])
    ->name('macro_checker.access');
Route::post('/encoder/checker_1/ai-checker/access', [\App\Http\Controllers\MacroCheckerController::class, 'accessUpdate'])
    ->name('macro_checker.access.update');

// 🌙 Night run — CEO lang ang bawat isa (tinitingnan sa controller).
Route::post('/encoder/checker_1/settings/night', [\App\Http\Controllers\NightRunController::class, 'settings'])
    ->name('night_run.settings');
Route::post('/encoder/checker_1/ai-checker/night/run-now', [\App\Http\Controllers\NightRunController::class, 'runNow'])
    ->name('night_run.run_now');
Route::post('/encoder/checker_1/ai-checker/night/{step}/retry-failed', [\App\Http\Controllers\NightRunController::class, 'retryFailed'])
    ->whereNumber('step')
    ->name('night_run.retry_failed');
Route::get('/encoder/checker_1/ai-checker/night/{step}/rows', [\App\Http\Controllers\NightRunController::class, 'rows'])
    ->whereNumber('step')
    ->name('night_run.rows');
Route::get('/macro_output/download', [MacroOutputController::class, 'download'])->name('macro_output.download');
Route::post('/macro_output/validate-items', [MacroOutputController::class, 'validateItems']);
Route::post('/macro_output/validate1', [MacroOutputController::class, 'validateCheckerToFix'])
  ->name('macro_output.validate1');
  Route::get('/macro_output/validated-summary', [MacroOutputController::class, 'validatedSummary'])
    ->name('macro_output.validated_summary');


Route::get('/encoder/page-name', [MacroOutputPageNameController::class, 'index'])
    ->name('encoder.page-name');
    Route::get('/encoder/pending-rate', [EncoderPendingRateController::class, 'index'])->name('encoder.pending-rate');
    Route::post('/macro_output/pancake-more', [MacroOutputController::class, 'pancakeMore'])
    ->name('macro_output.pancake_more');
    Route::get('jnt/address', [JntAddressController::class, 'index'])->name('jnt.address');
Route::get('jnt/address/search', [JntAddressController::class, 'search'])->name('jnt.address.search');



// Checker 2 GSheet Settings Routes
Route::get('checker_2/gsheet/settings', [Checker2GsheetController::class, 'index'])->name('checker2.settings.index');
    Route::post('checker_2/gsheet/settings', [Checker2GsheetController::class, 'store'])->name('checker2.settings.store');
    Route::put('checker_2/gsheet/settings/{id}', [Checker2GsheetController::class, 'update'])->name('checker2.settings.update');
    Route::delete('checker_2/gsheet/settings/{id}', [Checker2GsheetController::class, 'destroy'])->name('checker2.settings.delete');
    Route::get('/checker_2/gsheet/import', [Checker2GsheetController::class, 'showImportPage']);
Route::post('/checker_2/gsheet/import', [Checker2GsheetController::class, 'import']);


Route::get('/ads-manager/import-form', [AdsManagerReportController::class, 'showImportForm'])->name('ads-manager.import-form');
Route::post('/ads-manager/import', [AdsManagerReportController::class, 'import'])->name('ads-manager.import');

Route::get('/ads-manager/edit-messaging-template', [AdCampaignCreativeController::class, 'editMessagingTemplate'])->name('ads_manager_creatives.edit');
Route::post('/ads-manager/edit-messaging-template', [AdCampaignCreativeController::class, 'bulkUpdate'])->name('ads_manager_creatives.bulk_update');
Route::put('/ads-manager/edit-messaging-template/{id}', [AdCampaignCreativeController::class, 'update'])->name('ads_manager_creatives.update');

// Ads Manager Reports - Import (simple status)
Route::get('/ads_manager/report', [\App\Http\Controllers\AdsManagerReportController::class, 'index'])
    ->name('ads_manager.report');

Route::post('/ads_manager/report', [\App\Http\Controllers\AdsManagerReportController::class, 'store'])
    ->name('ads_manager.report.store');

// JSON status endpoint for polling (no full reload)
Route::get('/ads_manager/report/status', [\App\Http\Controllers\AdsManagerReportController::class, 'status'])
    ->name('ads_manager.report.status');

// Facebook (Meta Ads API): connect ng sariling Facebook, Compare with uploads, Sync now, write mode (CEO).
Route::get('/ads_manager/meta/connect', [\App\Http\Controllers\MetaAdsController::class, 'connect'])->name('ads_manager.meta.connect');
Route::get('/ads_manager/meta/callback', [\App\Http\Controllers\MetaAdsController::class, 'callback'])->name('ads_manager.meta.callback');
Route::post('/ads_manager/meta/disconnect', [\App\Http\Controllers\MetaAdsController::class, 'disconnect'])->name('ads_manager.meta.disconnect');
Route::post('/ads_manager/meta/compare', [\App\Http\Controllers\MetaAdsController::class, 'compare'])->name('ads_manager.meta.compare');
Route::post('/ads_manager/meta/sync', [\App\Http\Controllers\MetaAdsController::class, 'sync'])->name('ads_manager.meta.sync');
// Spec 288: the live state of a sync run (polled by the card while it is queued or running).
Route::get('/ads_manager/meta/sync/status', [\App\Http\Controllers\MetaAdsController::class, 'syncStatus'])->name('ads_manager.meta.sync.status');
Route::post('/ads_manager/meta/write-mode', [\App\Http\Controllers\MetaAdsController::class, 'writeMode'])->name('ads_manager.meta.write_mode');
Route::post('/ads_manager/meta/accounts', [\App\Http\Controllers\MetaAdsController::class, 'accounts'])->name('ads_manager.meta.accounts');
// Spec 281: ang Meta app (App ID, App Secret, Configuration ID) ng site, CEO lang.
Route::post('/ads_manager/meta/app', [\App\Http\Controllers\MetaAdsController::class, 'saveApp'])->name('ads_manager.meta.app');
Route::post('/ads_manager/meta/app/test', [\App\Http\Controllers\MetaAdsController::class, 'testApp'])->name('ads_manager.meta.app.test');
// Spec 284: balance, spend cap, payment method at status ng bawat ad account (read-only sa Meta).
Route::get('/ads_manager/meta/ad-accounts', [\App\Http\Controllers\MetaAdsController::class, 'adAccounts'])->name('ads_manager.meta.ad_accounts');
Route::post('/ads_manager/meta/ad-accounts/refresh', [\App\Http\Controllers\MetaAdsController::class, 'refreshAdAccounts'])->name('ads_manager.meta.ad_accounts.refresh');

    Route::get('/ads_manager/cpp', [\App\Http\Controllers\CPPController::class, 'index'])->name('ads_manager.cpp');
    Route::get('/ads_manager/cpp/data', [\App\Http\Controllers\CPPController::class, 'data'])
    ->name('ads_manager.cpp.data');

    // Snapshot capture — hit when user clicks the Copy Table button sa /cpp.
    // Saves the current /cpp matrix (today only) sa cpp_snapshots, bucket
    // auto-derived from PH-local click time.
    Route::post('/ads_manager/cpp/snapshot', [\App\Http\Controllers\CPPController::class, 'saveSnapshot'])
        ->name('ads_manager.cpp.snapshot');

    // Timeline view — grid of buckets × dates with click-to-detail modal.
    Route::get('/ads_manager/cpp/timeline',        [\App\Http\Controllers\CPPController::class, 'timeline'])
        ->name('ads_manager.cpp.timeline');
    Route::get('/ads_manager/cpp/timeline/data',   [\App\Http\Controllers\CPPController::class, 'timelineData'])
        ->name('ads_manager.cpp.timeline.data');
    // Spec 288: CPP per page per hour of one day (the hourly view of the timeline).
    Route::get('/ads_manager/cpp/timeline/hourly', [\App\Http\Controllers\CPPController::class, 'timelineHourly'])
        ->name('ads_manager.cpp.timeline.hourly');
    // Spec 291: the day's Total of the hourly view per hour, one row per date (the Hourly totals view).
    Route::get('/ads_manager/cpp/timeline/hourly-totals', [\App\Http\Controllers\CPPController::class, 'timelineHourlyTotals'])
        ->name('ads_manager.cpp.timeline.hourly_totals');
    Route::get('/ads_manager/cpp/timeline/detail', [\App\Http\Controllers\CPPController::class, 'timelineDetail'])
        ->name('ads_manager.cpp.timeline.detail');
    Route::get(
    '/ads_manager/pancake-subscription-checker',
    [PancakeSubscriptionCheckerController::class, 'index']
)->name('ads_manager.pancake_subscription_checker');

Route::get('/ads_manager/campaigns', [AdsManagerCampaignsController::class, 'index'])
     ->name('ads_manager.campaigns');

     Route::get('/ads_manager/campaigns/data', [AdsManagerCampaignsController::class, 'data'])
        ->name('ads_manager.campaigns.data');

     // Batched data endpoint — fetches multiple pages' campaigns in ONE request.
     // Used by /owner/private "Expand all" para mawala yung N parallel HTTP calls.
     // Frontend falls back to per-page data() endpoint kung mag-fail.
     Route::post('/ads_manager/campaigns/batch-data', [AdsManagerCampaignsController::class, 'batchData'])
        ->name('ads_manager.campaigns.batch-data');

     // Creative preview popup (FB post embed + welcome msg / quick replies preview).
     // Used by /owner/private expanded-campaigns panel.
     Route::get('/ads_manager/creative-preview', [AdsManagerCampaignsController::class, 'creativePreview'])
        ->name('ads_manager.creative-preview');

     // Read-only catalog viewer (ad_catalog table). Mini Ads Manager-style tree
     // (Campaign → Ad Set → Ad) lazy-loaded on expand. Data from ad_catalog only.
     // Auto-maintained sa uploads.
     Route::get('/ads_manager/catalog',          [\App\Http\Controllers\AdsManagerCatalogController::class, 'index'])
        ->name('ads_manager.catalog');
     Route::get('/ads_manager/catalog/adsets',   [\App\Http\Controllers\AdsManagerCatalogController::class, 'adsets'])
        ->name('ads_manager.catalog.adsets');
     Route::get('/ads_manager/catalog/ads',      [\App\Http\Controllers\AdsManagerCatalogController::class, 'ads'])
        ->name('ads_manager.catalog.ads');

     // History — daily change log derived from spend transitions.
     Route::get('/ads_manager/campaigns/history',      [AdsManagerCampaignsController::class, 'history'])
        ->name('ads_manager.campaigns.history');
     Route::get('/ads_manager/campaigns/history/data', [AdsManagerCampaignsController::class, 'historyData'])
        ->name('ads_manager.campaigns.history.data');

     // Ads daily output (spec 266): bagong ads, pinatay, binuhay, budget changes at promo kada araw. Access ayon sa nav-settings.
     Route::get('/ads_manager/daily-output', [\App\Http\Controllers\AdsDailyOutputController::class, 'index'])
        ->name('ads_manager.daily_output');

     // Manual campaign ownership tagging — used by history page dropdown.
     Route::get ('/ads_manager/campaigns/assignments',         [\App\Http\Controllers\CampaignAssignmentController::class, 'list'])
        ->name('ads_manager.campaigns.assignments.list');
     Route::post('/ads_manager/campaigns/assignments',         [\App\Http\Controllers\CampaignAssignmentController::class, 'save'])
        ->name('ads_manager.campaigns.assignments.save');
     Route::get ('/ads_manager/campaigns/assignments/history', [\App\Http\Controllers\CampaignAssignmentController::class, 'history'])
        ->name('ads_manager.campaigns.assignments.history');
     // Full audit log page (with filters + pagination)
     Route::get ('/ads_manager/campaigns/assignments/log', [\App\Http\Controllers\CampaignAssignmentController::class, 'logPage'])
        ->name('ads_manager.campaigns.assignments.log');
     Route::get ('/ads_manager/employees',                     [\App\Http\Controllers\CampaignAssignmentController::class, 'employees'])
        ->name('ads_manager.employees');

     // TEMP diagnostic — verify earliest day / starts in DB. Remove after debug.
     Route::get('/ads_manager/campaigns/_diag', [AdsManagerCampaignsController::class, 'diag'])
        ->name('ads_manager.campaigns.diag');

    Route::get('/ads_manager/insights', [AdsInsightsController::class, 'index'])->name('ads.insights.index');
    Route::post('/ads_manager/insights/analyze',
    [\App\Http\Controllers\AdsInsightsController::class, 'analyze']
)->name('ads.insights.analyze')->middleware('throttle:20,1'); // 20 req / minute
    Route::get('/ads_manager/insights/preview', [AdsInsightsController::class, 'preview'])->name('ads.insights.preview');

    
    Route::get('/task/my-everyday-task', [EverydayTaskController::class, 'index'])->name('everyday-tasks.index');
    Route::post('/task/my-everyday-task', [EverydayTaskController::class, 'store'])->name('everyday-tasks.store');
    Route::put('/task/my-everyday-task/{id}', [EverydayTaskController::class, 'update'])->name('everyday-tasks.update');
    Route::delete('/task/my-everyday-task/{id}', [EverydayTaskController::class, 'destroy'])->name('everyday-tasks.destroy');
    Route::get('/task/create-everyday-task', [EverydayTaskController::class, 'showCreateForm'])->name('everyday-task.create-form');
Route::post('/task/create-everyday-task', [EverydayTaskController::class, 'store'])->name('everyday-task.store');

    Route::get('/orders/tally', [OrderTallyController::class, 'index'])->name('orders.tally');
    Route::get('/orders/tally/{date}', [OrderTallyController::class, 'show'])->name('orders.tally.show');

    // ✅ Likha Order (multi-sheet support)

Route::get('/likha_order_import', [LikhaOrderImportController::class, 'index']);
Route::post('/likha_order_import/start', [LikhaOrderImportController::class, 'start']);
Route::post('/likha_order_import/{setting}/start', [LikhaOrderImportController::class, 'startOne'])->whereNumber('setting');
Route::get('/likha_order_import/status', [LikhaOrderImportController::class, 'status']);

Route::get('/likha_order_import/settings', [LikhaOrderSettingController::class, 'settings']);
Route::post('/likha_order_import/settings', [LikhaOrderSettingController::class, 'store']);
Route::put('/likha_order_import/settings/{id}', [LikhaOrderSettingController::class, 'update']);
Route::delete('/likha_order_import/settings/{id}', [LikhaOrderSettingController::class, 'destroy']);
Route::post('/likha_order_import/settings/{id}/archive', [LikhaOrderSettingController::class, 'archive'])
     ->name('likha_order.settings.archive');
Route::post('/likha_order_import/settings/{id}/unarchive', [LikhaOrderSettingController::class, 'unarchive'])
     ->name('likha_order.settings.unarchive');

// Existing view page mo (keep)
Route::match(['get','delete'], '/likha_order/view', [LikhaOrderImportController::class, 'view']);


// ── GSheet Groups (likha → macro → after-macro matrix + live values) ──
Route::get   ('/gsheet_groups',              [\App\Http\Controllers\GsheetGroupController::class, 'index']);
Route::post  ('/gsheet_groups',              [\App\Http\Controllers\GsheetGroupController::class, 'store']);
Route::get   ('/gsheet_groups/{id}/values',  [\App\Http\Controllers\GsheetGroupController::class, 'values'])->whereNumber('id');
Route::put   ('/gsheet_groups/{id}',         [\App\Http\Controllers\GsheetGroupController::class, 'update'])->whereNumber('id');
Route::delete('/gsheet_groups/{id}',         [\App\Http\Controllers\GsheetGroupController::class, 'destroy'])->whereNumber('id');
Route::post  ('/gsheet_groups/{id}/stop',    [\App\Http\Controllers\GsheetGroupController::class, 'stop'])->whereNumber('id');
Route::post  ('/gsheet_groups/{id}/resume',  [\App\Http\Controllers\GsheetGroupController::class, 'resume'])->whereNumber('id');
Route::post  ('/gsheet_groups/{id}/clear-logs', [\App\Http\Controllers\GsheetGroupController::class, 'clearLogs'])->whereNumber('id');
Route::post  ('/gsheet_groups/{id}/delete-rows', [\App\Http\Controllers\GsheetGroupController::class, 'deleteRows'])->whereNumber('id');
Route::get   ('/gsheet_groups/history',          [\App\Http\Controllers\GsheetGroupController::class, 'history']);
Route::get   ('/gsheet_groups/deletion/{run}/status', [\App\Http\Controllers\GsheetGroupController::class, 'deletionStatus'])->whereNumber('run');


// ── Conversation Tracker import ──────────────────────────────────────
Route::get ('/conversation/tracker',        [\App\Http\Controllers\ConversationTrackerImportController::class, 'index'])
    ->name('conversation.tracker');
Route::post('/conversation/tracker/start',  [\App\Http\Controllers\ConversationTrackerImportController::class, 'start'])
    ->name('conversation.tracker.start');
Route::get ('/conversation/tracker/status', [\App\Http\Controllers\ConversationTrackerImportController::class, 'status'])
    ->name('conversation.tracker.status');
Route::match(['get','delete'], '/conversation/tracker/view', [\App\Http\Controllers\ConversationTrackerImportController::class, 'view'])
    ->name('conversation.tracker.view');
Route::delete('/conversation/tracker/view/{id}', [\App\Http\Controllers\ConversationTrackerImportController::class, 'destroyRow'])
    ->whereNumber('id')
    ->name('conversation.tracker.row.delete');
Route::get('/conversation/tracker/stats', [\App\Http\Controllers\ConversationTrackerImportController::class, 'stats'])
    ->name('conversation.tracker.stats');
Route::get('/conversation/tracker/compare', [\App\Http\Controllers\ConversationTrackerImportController::class, 'compare'])
    ->name('conversation.tracker.compare');

// Flow Templates editor (per-page bubble library)
Route::get ('/conversation/tracker/flows', [\App\Http\Controllers\ConversationTrackerImportController::class, 'flowsIndex'])
    ->name('conversation.tracker.flows');
Route::post('/conversation/tracker/flows/save', [\App\Http\Controllers\ConversationTrackerImportController::class, 'flowsSave'])
    ->name('conversation.tracker.flows.save');
Route::post('/conversation/tracker/flows/upload', [\App\Http\Controllers\ConversationTrackerImportController::class, 'flowsUpload'])
    ->middleware('throttle:30,1')
    ->name('conversation.tracker.flows.upload');

Route::get   ('/conversation/tracker/settings', [\App\Http\Controllers\ConversationTrackerSettingController::class, 'settings'])
    ->name('conversation.tracker.settings');
Route::post  ('/conversation/tracker/settings', [\App\Http\Controllers\ConversationTrackerSettingController::class, 'store']);
Route::put   ('/conversation/tracker/settings/{id}', [\App\Http\Controllers\ConversationTrackerSettingController::class, 'update']);
Route::delete('/conversation/tracker/settings/{id}', [\App\Http\Controllers\ConversationTrackerSettingController::class, 'destroy']);
Route::get   ('/conversation/tracker/settings/fetch-sheets', [\App\Http\Controllers\ConversationTrackerSettingController::class, 'fetchSheetTabs'])
    ->name('conversation.tracker.fetch-sheets');


    // ✅ Cancel Detector (Phase 1: gsheet upload only; Phase 2 will add AI classification)
Route::get ('/conversation/cancel-detector',        [\App\Http\Controllers\CancelDetectorImportController::class, 'index'])
    ->name('conversation.cancel-detector');
Route::post('/conversation/cancel-detector/start',  [\App\Http\Controllers\CancelDetectorImportController::class, 'start'])
    ->name('conversation.cancel-detector.start');
Route::get ('/conversation/cancel-detector/status', [\App\Http\Controllers\CancelDetectorImportController::class, 'status'])
    ->name('conversation.cancel-detector.status');
Route::match(['get','delete'], '/conversation/cancel-detector/view', [\App\Http\Controllers\CancelDetectorImportController::class, 'view'])
    ->name('conversation.cancel-detector.view');
Route::delete('/conversation/cancel-detector/view/{id}', [\App\Http\Controllers\CancelDetectorImportController::class, 'destroyRow'])
    ->name('conversation.cancel-detector.row.delete');

Route::get   ('/conversation/cancel-detector/settings', [\App\Http\Controllers\CancelDetectorSettingController::class, 'settings'])
    ->name('conversation.cancel-detector.settings');
Route::post  ('/conversation/cancel-detector/settings', [\App\Http\Controllers\CancelDetectorSettingController::class, 'store']);
Route::put   ('/conversation/cancel-detector/settings/{id}', [\App\Http\Controllers\CancelDetectorSettingController::class, 'update']);
Route::delete('/conversation/cancel-detector/settings/{id}', [\App\Http\Controllers\CancelDetectorSettingController::class, 'destroy']);
Route::post  ('/conversation/cancel-detector/settings/{id}/toggle-archive', [\App\Http\Controllers\CancelDetectorSettingController::class, 'toggleArchive'])
    ->name('conversation.cancel-detector.settings.toggle-archive');
Route::get   ('/conversation/cancel-detector/settings/fetch-sheets', [\App\Http\Controllers\CancelDetectorSettingController::class, 'fetchSheetTabs'])
    ->name('conversation.cancel-detector.fetch-sheets');


    // ✅ Macro GSheet

Route::put('/macro/settings/{id}', [MacroGsheetController::class, 'update'])->name('macro.settings.update');
Route::get('/macro/gsheet/settings', [MacroGsheetController::class, 'settings'])->name('macro.settings');
Route::post('/macro/gsheet/settings', [MacroGsheetController::class, 'storeSetting'])->name('macro.settings.store');
Route::delete('/macro/gsheet/settings/{id}', [MacroGsheetController::class, 'deleteSetting'])->name('macro.settings.delete');
Route::post('/macro/gsheet/settings/{id}/archive', [MacroGsheetController::class, 'archive'])->name('macro.settings.archive');
Route::post('/macro/gsheet/settings/{id}/unarchive', [MacroGsheetController::class, 'unarchive'])->name('macro.settings.unarchive');
// ✅ IMPORT UI (GET)
Route::get('/macro/gsheet/import', [MacroGsheetController::class, 'showImport'])
    ->name('macro.import.view');
// ✅ START IMPORT (POST)  <-- ITO ANG KULANG MO
Route::post('/macro/gsheet/import', [MacroGsheetController::class, 'import'])
    ->name('macro.import');
// ✅ STATUS POLL (GET)
Route::get('/macro/gsheet/import/status', [MacroGsheetController::class, 'status'])
    ->name('macro.import.status');
// ✅ FORCE STOP stuck run
Route::post('/macro/gsheet/import/cancel', [MacroGsheetController::class, 'cancelImport'])
    ->name('macro.import.cancel');
Route::get('/macro/gsheet/index', [MacroGsheetController::class, 'index'])->name('macro.index');
Route::delete('/macro/gsheet/delete-all', [MacroGsheetController::class, 'deleteAll'])->name('macro.deleteAll');


    // ✅ Tasks
    Route::get('/task/index', [TaskController::class, 'index'])->name('task.index');
    Route::get('/task/create', function () {
    $role = auth()->user()->employeeProfile?->role;
    // Spec 419-5: the Marketing - OIC checks also let in the Marketing Manager and any "- OIC" role of Marketing.
    if (!$role || (!\App\Support\AccountRoles::isCeoOrOwner($role) && !\App\Support\Roles::isMarketingOic($role))) abort(403);
    return app(\App\Http\Controllers\TaskController::class)->showCreateForm();
})->name('task.create.form');
Route::post('/task/create', [TaskController::class, 'create'])->name('task.create');
    Route::get('/task/my-tasks', [TaskController::class, 'myTasks'])->name('task.my-tasks');
    Route::post('/task/update-status', [TaskController::class, 'updateStatus'])->name('task.updateStatus');
    Route::post('/task/update-creator-remarks', [TaskController::class, 'updateCreatorRemarks'])->name('task.updateCreatorRemarks');
    Route::get('/task/team-tasks', function () {
    $role = auth()->user()->employeeProfile?->role;
    // Spec 419-5: the Marketing - OIC checks also let in the Marketing Manager and any "- OIC" role of Marketing.
    if (!$role || (!\App\Support\AccountRoles::isCeoOrOwner($role) && !\App\Support\Roles::isMarketingOic($role))) abort(403);
    return app(\App\Http\Controllers\TaskController::class)->teamTasks(request());
})->name('task.team-tasks');


Route::post('/task/update-team-task', [TaskController::class, 'updateTeamTask'])->name('task.updateTeamTask');


    // ✅ MES Segregator
    Route::get('/data_encoder/mes-segregator', [MesSegregatorController::class, 'index'])->name('mes.index');
    Route::post('/data_encoder/mes-segregator', [MesSegregatorController::class, 'segregate'])->name('mes.segregate');
    Route::get('/mes-download/{filename}', [MesSegregatorController::class, 'download'])->name('mes.download');

    // ✅ Dashboard
    Route::get('/', fn () => view('dashboard', ['heading' => 'Home']));
    Route::view('/encoded_vs_upload', 'encoded_vs_upload')->name('encoded_vs_upload');

    // ✅ Ads
    Route::get('/ads_manager/ads', [AdsViewController::class, 'index']);
    Route::get('/fb_ads_data', [FacebookAdsController::class, 'fetch'])->name('fb_ads.fetch');
    
    Route::get('/cpp', function () {
    $role = auth()->user()->employeeProfile?->role;
    // Spec 419-5: every marketing role (App\Support\Roles), as Marketing Staff 1, Marketing and Marketing - OIC before.
    if (!$role || (!\App\Support\AccountRoles::isCeoOrOwner($role) && !\App\Support\Roles::isMarketing($role))) abort(403);
    return app(\App\Http\Controllers\CPPReportController::class)->index();
});



    // ✅ Role Management
    Route::get('/roles/index', [\App\Http\Controllers\RoleController::class, 'index']);
    Route::post('/roles/store', [\App\Http\Controllers\RoleController::class, 'store'])->name('roles.store');
    Route::post('/roles/update/{id}', [\App\Http\Controllers\RoleController::class, 'update'])->name('roles.update');
    // ✅ Ads Manager
    Route::view('/ads_manager/campaign', 'ads_manager.campaign');
    Route::view('/ads_manager/index', 'ads_manager.index');
    Route::post('/ads_manager/index', [FromAdsManagerController::class, 'store']);
    Route::get('/ads_manager/view', [FromAdsManagerController::class, 'view'])->name('ads_manager.view');
    Route::post('/ads_manager/update_field', [FromAdsManagerController::class, 'updateField']);
    Route::post('/ads_manager/delete_row', [FromAdsManagerController::class, 'deleteRow']);
    Route::post('/ads_manager/campaign', [OfflineAdController::class, 'store'])->name('offline_ads.campaign');
    Route::get('/ads_manager/campaign_view', [OfflineAdController::class, 'index'])->name('offline_ads.campaign_view');
    Route::delete('/ads_manager/campaign', [OfflineAdController::class, 'deleteAll'])->name('offline_ads.delete_all');
    Route::get('/ads_manager/ads_manager', [AdsManagerController::class, 'index'])->name('ads_manager.index');
    Route::get('/ads_manager/adsets', [AdsManagerController::class, 'adsets'])->name('ads_manager.adsets');

    // ✅ GSheet Import (General)
    // Amendment 462-1: Owner, CEO and a role with a nav link to it visible (403 for the rest).
    Route::get('/import_gsheet/settings', [GsheetSettingController::class, 'edit'])->middleware(\App\Http\Middleware\NavAccessOnly::class . ':/import_gsheet/settings');
    Route::post('/import_gsheet/settings', [GsheetSettingController::class, 'update'])->middleware(\App\Http\Middleware\NavAccessOnly::class . ':/import_gsheet/settings');
    Route::match(['get', 'post'], '/import_gsheet', [GoogleSheetImportController::class, 'import']);
    Route::get('/from_gsheet', [FromGsheetController::class, 'index']);

    // ✅ JNT Upload
    Route::view('/from_jnt', 'from_jnt');
    Route::post('/from_jnt', [FromJntController::class, 'store']);
    Route::get('/from_jnt_view', [FromJntController::class, 'index']);
    Route::get('/jnt/status-summary', [FromJntController::class, 'statusSummary'])
    ->name('jnt.status-summary');
    Route::get('/jnt/status-summary/details', [FromJntController::class, 'statusSummaryDetails'])
    ->name('jnt.status-summary.details');
    Route::get('/jnt/status-summary/rts-details', [FromJntController::class, 'statusSummaryRtsDetails'])
    ->name('jnt.status-summary.rts-details');

    Route::get('/jnt/dashboard', [FromJntController::class, 'index'])
    ->name('jnt.dashboard');
    Route::get('/jnt/status', [JntStatusController::class, 'index'])->name('jnt.status');

Route::get('/jnt/chatblast/gsheet/settings', [JntChatblastGsheetController::class, 'settings'])
    ->name('jnt.chatblast.gsheet.settings');

Route::post('/jnt/chatblast/gsheet/settings', [JntChatblastGsheetController::class, 'store'])
    ->name('jnt.chatblast.gsheet.settings.store');

Route::delete('/jnt/chatblast/gsheet/settings/{id}', [JntChatblastGsheetController::class, 'destroy'])
    ->name('jnt.chatblast.gsheet.settings.delete');

// ✅ EXPORT endpoint (button from /jnt/status)
Route::post('/jnt/status/export-to-gsheet', [JntStatusController::class, 'exportToGsheet'])
    ->name('jnt.status.export_to_gsheet');


    // /jnt/track-sync — API-based status refresh ng from_jnts (TRACKQUERY). Concept
    // ng /jnt_upload pero API ang source. Preview (dry-run) → Apply, may date range.
    Route::get ('/jnt/track-sync',              [\App\Http\Controllers\JntTrackSyncController::class, 'index'])  ->name('jnt.track-sync.index');
    Route::post('/jnt/track-sync/start',        [\App\Http\Controllers\JntTrackSyncController::class, 'start'])  ->middleware('throttle:30,1')->name('jnt.track-sync.start');
    Route::get ('/jnt/track-sync/status/{run}', [\App\Http\Controllers\JntTrackSyncController::class, 'status']) ->whereNumber('run')->name('jnt.track-sync.status');
    Route::get ('/jnt/track-sync/history',      [\App\Http\Controllers\JntTrackSyncController::class, 'history'])->name('jnt.track-sync.history');
    Route::post('/jnt/track-sync/auto',         [\App\Http\Controllers\JntTrackSyncController::class, 'auto'])   ->middleware('throttle:30,1')->name('jnt.track-sync.auto');

    Route::get('/jnt_upload', [JntUploadController::class, 'index'])->name('jnt.upload.index');
    Route::post('/jnt_upload', [JntUploadController::class, 'store'])->name('jnt.upload.store');
    Route::get('/jnt_upload/status/{uploadLog}', [JntUploadController::class, 'status'])->name('jnt.upload.status');
    // JSON endpoint para sa client-side refresh ng history table sa bottom ng /jnt_upload.
    Route::get('/jnt_upload/history', [JntUploadController::class, 'history'])->name('jnt.upload.history');

    // /jnt_upload_v2 — multi-file uploader with precheck + history (parallel sa v1)
    Route::get   ('/jnt_upload_v2',                       [JntUploadV2Controller::class, 'index'])         ->name('jnt.upload.v2.index');
    Route::post  ('/jnt_upload_v2/precheck',              [JntUploadV2Controller::class, 'precheck'])      ->name('jnt.upload.v2.precheck');
    Route::post  ('/jnt_upload_v2/start',                 [JntUploadV2Controller::class, 'start'])         ->name('jnt.upload.v2.start');
    Route::get   ('/jnt_upload_v2/status/{runId}',        [JntUploadV2Controller::class, 'status'])        ->whereNumber('runId')->name('jnt.upload.v2.status');
    Route::get   ('/jnt_upload_v2/history',               [JntUploadV2Controller::class, 'history'])       ->name('jnt.upload.v2.history');
    Route::get   ('/jnt_upload_v2/history/{runId}',       [JntUploadV2Controller::class, 'historyDetail']) ->whereNumber('runId')->name('jnt.upload.v2.history.detail');
    Route::get   ('/jnt_upload_v2/data',                  [JntUploadV2Controller::class, 'dataIndex'])     ->name('jnt.upload.v2.data');
    Route::get   ('/jnt_upload_v2/data/query',            [JntUploadV2Controller::class, 'dataQuery'])     ->name('jnt.upload.v2.data.query');
    Route::get   ('/jnt_upload_v2/coverage',              [JntUploadV2Controller::class, 'coverageIndex']) ->name('jnt.upload.v2.coverage');
    Route::get   ('/jnt_upload_v2/queue-status',          [JntUploadV2Controller::class, 'queueStatus'])   ->name('jnt.upload.v2.queue.status');
    Route::post  ('/jnt_upload_v2/cancel/{runId}',        [JntUploadV2Controller::class, 'cancelRun'])     ->whereNumber('runId')->name('jnt.upload.v2.cancel');
    Route::post  ('/jnt_upload_v2/clear-queue',           [JntUploadV2Controller::class, 'clearQueue'])    ->name('jnt.upload.v2.clear.queue');

    // /system-monitor — CEO-only system + DB + storage health dashboard
    Route::get   ('/system-monitor',         [SystemMonitorController::class, 'index']) ->name('system.monitor');
    Route::get   ('/system-monitor/data',    [SystemMonitorController::class, 'data'])  ->name('system.monitor.data');
    // Storage only (disk, database, binary logs): CEO and Marketing - OIC (spec 242)
    Route::get   ('/system-monitor/storage', [SystemMonitorController::class, 'storage'])->name('system.monitor.storage');

    // Consolidate/merge controls per-run (manual button + pause/resume/cancel)
    Route::post  ('/jnt_upload_v2/run/{runId}/start-merge',    [JntUploadV2Controller::class, 'startMerge'])         ->whereNumber('runId')->name('jnt.upload.v2.merge.start');
    Route::post  ('/jnt_upload_v2/run/{runId}/pause',          [JntUploadV2Controller::class, 'pauseRun'])           ->whereNumber('runId')->name('jnt.upload.v2.merge.pause');
    Route::post  ('/jnt_upload_v2/run/{runId}/resume',         [JntUploadV2Controller::class, 'resumeRun'])          ->whereNumber('runId')->name('jnt.upload.v2.merge.resume');
    Route::post  ('/jnt_upload_v2/run/{runId}/request-cancel', [JntUploadV2Controller::class, 'requestCancelMerge']) ->whereNumber('runId')->name('jnt.upload.v2.merge.cancel');

    // /jnt_upload_v2/pipeline — manual per-phase control with 3-table dashboard.
    // Run-less (processes whole table) — useful para sa debugging / fallback recovery.
    Route::get   ('/jnt_upload_v2/pipeline',                    [\App\Http\Controllers\JntV2PipelineController::class, 'index'])      ->name('jnt.upload.v2.pipeline');
    Route::get   ('/jnt_upload_v2/pipeline/data/staging',       [\App\Http\Controllers\JntV2PipelineController::class, 'dataStaging']);
    Route::get   ('/jnt_upload_v2/pipeline/data/winners',       [\App\Http\Controllers\JntV2PipelineController::class, 'dataWinners']);
    Route::get   ('/jnt_upload_v2/pipeline/data/final',         [\App\Http\Controllers\JntV2PipelineController::class, 'dataFinal']);
    Route::post  ('/jnt_upload_v2/pipeline/run-phase1',         [\App\Http\Controllers\JntV2PipelineController::class, 'runPhase1']);
    Route::post  ('/jnt_upload_v2/pipeline/run-phase2',         [\App\Http\Controllers\JntV2PipelineController::class, 'runPhase2']);
    Route::post  ('/jnt_upload_v2/pipeline/clear/{table}',      [\App\Http\Controllers\JntV2PipelineController::class, 'clearTable']);
    Route::get   ('/jnt_upload_v2/pipeline/progress',           [\App\Http\Controllers\JntV2PipelineController::class, 'progress']);

    // /queue-manager — system-wide queue dashboard (CEO + MOIC)
    Route::get   ('/queue-manager',                       [\App\Http\Controllers\QueueManagerController::class, 'index'])           ->name('queue.manager.index');
    Route::get   ('/queue-manager/data',                  [\App\Http\Controllers\QueueManagerController::class, 'data'])            ->name('queue.manager.data');
    Route::get   ('/queue-manager/history',               [\App\Http\Controllers\QueueManagerController::class, 'history'])         ->name('queue.manager.history');
    Route::get   ('/queue-manager/history/data',          [\App\Http\Controllers\QueueManagerController::class, 'historyData'])     ->name('queue.manager.history.data');
    Route::post  ('/queue-manager/restart-workers',       [\App\Http\Controllers\QueueManagerController::class, 'restartWorkers']) ->name('queue.manager.restart');
    Route::post  ('/queue-manager/clear-pending',         [\App\Http\Controllers\QueueManagerController::class, 'clearPending'])    ->name('queue.manager.clear.pending');
    Route::post  ('/queue-manager/clear-failed',          [\App\Http\Controllers\QueueManagerController::class, 'clearFailed'])     ->name('queue.manager.clear.failed');
    Route::post  ('/queue-manager/nuclear-reset',         [\App\Http\Controllers\QueueManagerController::class, 'nuclearReset'])    ->name('queue.manager.nuclear');
    Route::view('/jnt_update', 'jnt_update');
    Route::post('/jnt_update', [FromJntController::class, 'updateOrInsert']);
    Route::get('/jnt_rts', [FromJntController::class, 'rtsView']);
    Route::get('/jnt/hold', [JntHoldController::class, 'index'])->name('jnt.hold');
    Route::get('/jnt/hold/download', [JntHoldDownloadController::class, 'index'])->name('jnt.hold.download');
    Route::get('/jnt/hold/export', [JntHoldDownloadController::class, 'export'])->name('jnt.hold.export');
    // Orders-per-item (per date) — LAHAT ng orders mula macro_output, base item name,
    // order count (di units). Hiwalay sa JNT (galing sa macro_output).
    Route::get('/macro/orders', [\App\Http\Controllers\MacroOrdersController::class, 'index'])->name('macro.orders');

    // /macro/barcodes — Bundle Barcode Generator (per ITEM_NAME + date; QR labels + copy table)
    Route::get ('/macro/barcodes',       [\App\Http\Controllers\BarcodeGeneratorController::class, 'index'])   ->name('macro.barcodes.index');
    Route::get ('/macro/barcodes/data',  [\App\Http\Controllers\BarcodeGeneratorController::class, 'data'])    ->name('macro.barcodes.data');
    Route::post('/macro/barcodes/print', [\App\Http\Controllers\BarcodeGeneratorController::class, 'logPrint'])->name('macro.barcodes.print');
    Route::get ('/macro/barcodes/logs',  [\App\Http\Controllers\BarcodeGeneratorController::class, 'logs'])    ->name('macro.barcodes.logs');

    // /prompt-generator — Chatbot Sales Prompt Generator V2 (deterministic client-side + AI image auto-fill)
    Route::get ('/prompt-generator',               [\App\Http\Controllers\PromptGeneratorController::class, 'index'])        ->name('prompt.generator.index');
    Route::post('/prompt-generator/analyze-image', [\App\Http\Controllers\PromptGeneratorController::class, 'analyzeImage']) ->middleware('throttle:30,1')->name('prompt.generator.analyze');
    Route::post('/prompt-generator/save',          [\App\Http\Controllers\PromptGeneratorController::class, 'save'])         ->middleware('throttle:120,1')->name('prompt.generator.save');
    Route::post('/prompt-generator/main-flow',     [\App\Http\Controllers\PromptGeneratorController::class, 'mainFlow'])     ->middleware('throttle:40,1')->name('prompt.generator.mainflow');
    Route::post('/prompt-generator/sequence',      [\App\Http\Controllers\PromptGeneratorController::class, 'sequence'])     ->middleware('throttle:40,1')->name('prompt.generator.sequence');
    Route::post('/prompt-generator/test',          [\App\Http\Controllers\PromptGeneratorController::class, 'testChat'])     ->middleware('throttle:60,1')->name('prompt.generator.test');
    Route::get ('/prompt-generator/settings',            [\App\Http\Controllers\PromptGeneratorController::class, 'settingsPage'])      ->name('prompt.generator.settings.get');
    Route::get ('/prompt-generator/settings/protection', [\App\Http\Controllers\PromptGeneratorController::class, 'settingsProtection'])->name('prompt.generator.settings.protection');
    Route::get ('/prompt-generator/settings/prompts',    [\App\Http\Controllers\PromptGeneratorController::class, 'settingsPrompts'])   ->name('prompt.generator.settings.prompts');
    Route::post('/prompt-generator/prompts',             [\App\Http\Controllers\PromptGeneratorController::class, 'savePrompt'])        ->middleware('throttle:60,1')->name('prompt.generator.prompts.save');
    Route::post('/prompt-generator/prompts/reset',       [\App\Http\Controllers\PromptGeneratorController::class, 'resetPrompt'])       ->middleware('throttle:60,1')->name('prompt.generator.prompts.reset');
    Route::post('/prompt-generator/prompts/restore',     [\App\Http\Controllers\PromptGeneratorController::class, 'restorePrompt'])     ->middleware('throttle:60,1')->name('prompt.generator.prompts.restore');
    Route::post('/prompt-generator/settings',      [\App\Http\Controllers\PromptGeneratorController::class, 'saveSettings']) ->middleware('throttle:60,1')->name('prompt.generator.settings.save');
    Route::post('/prompt-generator/settings/reset',[\App\Http\Controllers\PromptGeneratorController::class, 'resetSettings'])->middleware('throttle:60,1')->name('prompt.generator.settings.reset');
    Route::get ('/prompt-generator/history',       [\App\Http\Controllers\PromptGeneratorController::class, 'history'])      ->name('prompt.generator.history');
    Route::get ('/prompt-generator/history/{id}',  [\App\Http\Controllers\PromptGeneratorController::class, 'historyDetail'])->whereNumber('id')->name('prompt.generator.history.detail');

    // /item — Item-first HOLD view (Item → Page → Campaign), per-item photo
    Route::get ('/item',        [\App\Http\Controllers\ItemController::class, 'index'])      ->name('item.index');
    Route::get ('/item/data',   [\App\Http\Controllers\ItemController::class, 'data'])       ->name('item.data');
    Route::get ('/item/images', [\App\Http\Controllers\ItemController::class, 'images'])     ->name('item.images');
    Route::get ('/item/suppliers', [\App\Http\Controllers\ItemController::class, 'suppliers']) ->name('item.suppliers');
    Route::get ('/item/worklist',  [\App\Http\Controllers\ItemController::class, 'worklist'])  ->name('item.worklist'); // CEO lang: sourcing worklists
    Route::get ('/item/stock',     [\App\Http\Controllers\ItemController::class, 'stock'])     ->name('item.stock');    // stock gauge, DOI, order qty, item values
    Route::get ('/item/photo',  [\App\Http\Controllers\ItemController::class, 'photoForm'])  ->name('item.photo');
    Route::post('/item/photo',  [\App\Http\Controllers\ItemController::class, 'photoStore']) ->middleware('throttle:60,1')->name('item.photo.store');
    Route::post('/item/image',        [\App\Http\Controllers\ItemController::class, 'uploadImage'])->middleware('throttle:60,1')->name('item.image');
    // Supplier quotes (CEO lang): may supplier na ba ang item, magkano kada supplier — hiwalay sa PO
    Route::get ('/item/quotes',        [\App\Http\Controllers\ItemController::class, 'quotes'])     ->name('item.quotes');
    Route::post('/item/quotes',        [\App\Http\Controllers\ItemController::class, 'quoteSave'])  ->middleware('throttle:60,1')->name('item.quotes.save');
    Route::post('/item/quotes/delete', [\App\Http\Controllers\ItemController::class, 'quoteDelete'])->middleware('throttle:60,1')->name('item.quotes.delete');
    Route::post('/item/category',        [\App\Http\Controllers\ItemController::class, 'categorySave'])       ->middleware('throttle:60,1')->name('item.category.save');
    Route::post('/item/supply-settings', [\App\Http\Controllers\ItemController::class, 'supplySettingsSave']) ->middleware('throttle:60,1')->name('item.supply-settings.save');
    // Item edit logs (CEO + Marketing - OIC): sino ang nag-edit ng ano sa /item, luma → bago
    Route::get ('/item/edit-logs',     [\App\Http\Controllers\ItemController::class, 'editLogs'])          ->name('item.edit-logs');
    Route::post('/item/image/delete', [\App\Http\Controllers\ItemController::class, 'deleteImage'])->middleware('throttle:60,1')->name('item.image.delete');

    // ── /astra — in-site AI chat (OpenAI via server-side proxy; key sa .env lang).
    //    Lahat ng naka-login (for now). Bawat conversation ay sa may-ari lang.
    Route::middleware('auth')->prefix('astra')->name('astra.')->group(function () {
        Route::get   ('/',                          [\App\Http\Controllers\AstraChatController::class, 'index'])        ->name('index');
        Route::get   ('/conversations',             [\App\Http\Controllers\AstraChatController::class, 'conversations'])->name('conversations');
        Route::get   ('/conversations/{id}',        [\App\Http\Controllers\AstraChatController::class, 'show'])         ->whereNumber('id')->name('show');
        Route::patch ('/conversations/{id}',        [\App\Http\Controllers\AstraChatController::class, 'rename'])       ->whereNumber('id')->name('rename');
        Route::delete('/conversations/{id}',        [\App\Http\Controllers\AstraChatController::class, 'destroy'])      ->whereNumber('id')->name('destroy');
        Route::get   ('/conversations/{id}/export', [\App\Http\Controllers\AstraChatController::class, 'export'])       ->whereNumber('id')->name('export');
        Route::post  ('/send',                      [\App\Http\Controllers\AstraChatController::class, 'send'])         ->middleware('throttle:30,1')->name('send');
        Route::post  ('/upload',                    [\App\Http\Controllers\AstraChatController::class, 'upload'])       ->middleware('throttle:60,1')->name('upload');
        Route::get   ('/attachments/{id}',          [\App\Http\Controllers\AstraChatController::class, 'attachment'])   ->whereNumber('id')->name('attachment');
    });

    // ── /boardroom — AI Boardroom: mga role (CEO/CTO/COO/Reviewer) na nag-uusap gamit ang HIWALAY na API call.
    //    CEO LANG. Bawat role ay may sariling API key (naka-encrypt; hindi bumabalik sa browser).
    Route::middleware(['auth', \App\Http\Middleware\EnsureCeo::class])->prefix('boardroom')->name('boardroom.')->group(function () {
        $room   = \App\Http\Controllers\Boardroom\BoardroomController::class;
        $agents = \App\Http\Controllers\Boardroom\AgentController::class;

        Route::get('/',       [$room, 'page'])  ->name('index');
        Route::get('/agents', [$agents, 'page'])->name('agents');
        Route::get('/resources', [\App\Http\Controllers\Boardroom\ResourceController::class, 'page'])->name('resources');

        Route::prefix('api')->middleware('throttle:240,1')->group(function () use ($room, $agents) {
            Route::get   ('/bootstrap',                 [$room, 'bootstrap'])       ->name('bootstrap');
            Route::post  ('/projects',                  [$room, 'storeProject'])    ->name('projects.store');
            Route::post  ('/projects/{id}/archive',     [$room, 'archiveProject'])  ->whereNumber('id')->name('projects.archive');
            Route::post  ('/meetings',                  [$room, 'storeMeeting'])    ->name('meetings.store');
            Route::get   ('/meetings/{id}',             [$room, 'showMeeting'])     ->whereNumber('id')->name('meetings.show');
            Route::post  ('/meetings/{id}/messages',    [$room, 'postMessage'])     ->whereNumber('id')->name('meetings.message');
            Route::post  ('/meetings/{id}/{action}',    [$room, 'action'])          ->whereNumber('id')->whereIn('action', ['start', 'pause', 'resume', 'stop', 'retry'])->name('meetings.action');
            Route::post  ('/decisions/{id}',            [$room, 'decide'])          ->whereNumber('id')->name('decisions.decide');
            Route::get   ('/knowledge',                 [$room, 'knowledge'])       ->name('knowledge');
            Route::post  ('/knowledge',                 [$room, 'storeKnowledge'])  ->name('knowledge.store');
            Route::delete('/knowledge/{id}',            [$room, 'destroyKnowledge'])->whereNumber('id')->name('knowledge.destroy');

            Route::get   ('/agents',                    [$agents, 'index'])             ->name('agents.index');
            Route::post  ('/agents',                    [$agents, 'store'])             ->name('agents.store');
            Route::put   ('/agents/{id}',               [$agents, 'update'])            ->whereNumber('id')->name('agents.update');
            Route::delete('/agents/{id}/credential',    [$agents, 'destroyCredential']) ->whereNumber('id')->name('agents.credential.destroy');
            Route::post  ('/agents/{id}/archive',       [$agents, 'archive'])           ->whereNumber('id')->name('agents.archive');
            Route::post  ('/agents/{id}/test',          [$agents, 'test'])              ->whereNumber('id')->middleware('throttle:20,1')->name('agents.test');
            Route::post  ('/agents/{id}/models',        [$agents, 'models'])            ->whereNumber('id')->middleware('throttle:20,1')->name('agents.models');
            Route::put   ('/groups/{id}',               [$agents, 'updateGroup'])       ->whereNumber('id')->name('groups.update');
            // Playbook kada role: mga aral na kusang natutunan sa chat, o tinype nang mano-mano
            $lessons = \App\Http\Controllers\Boardroom\LessonController::class;
            Route::get   ('/agents/{id}/lessons',       [$lessons, 'index'])            ->whereNumber('id')->name('lessons.index');
            Route::post  ('/agents/{id}/lessons',       [$lessons, 'store'])            ->whereNumber('id')->name('lessons.store');
            Route::put   ('/lessons/{id}',              [$lessons, 'update'])           ->whereNumber('id')->name('lessons.update');
            Route::delete('/lessons/{id}',              [$lessons, 'destroy'])          ->whereNumber('id')->name('lessons.destroy');

            // Resources registry: itinatala ng AI mula sa chat; dito nakikita, naitatama, at nabubura ng user
            $res = \App\Http\Controllers\Boardroom\ResourceController::class;
            Route::get   ('/resources',                 [$res, 'index'])                ->name('resources.index');
            Route::post  ('/resources',                 [$res, 'store'])                ->name('resources.store');
            Route::put   ('/resources/{id}',            [$res, 'update'])               ->whereNumber('id')->name('resources.update');
            Route::post  ('/resources/{id}/archive',    [$res, 'archive'])              ->whereNumber('id')->name('resources.archive');
            Route::delete('/resources/{id}',            [$res, 'destroy'])              ->whereNumber('id')->name('resources.destroy');
            Route::post  ('/resources/{id}/accounts',   [$res, 'storeAccount'])         ->whereNumber('id')->name('accounts.store');
            Route::put   ('/accounts/{id}',             [$res, 'updateAccount'])        ->whereNumber('id')->name('accounts.update');
            Route::delete('/accounts/{id}',             [$res, 'destroyAccount'])       ->whereNumber('id')->name('accounts.destroy');
            Route::post  ('/accounts/{id}/reveal',      [$res, 'reveal'])               ->whereNumber('id')->middleware('throttle:30,1')->name('accounts.reveal');
            Route::post  ('/changes/{id}/undo',         [$res, 'undo'])                 ->whereNumber('id')->name('changes.undo');

            Route::post  ('/capabilities',              [$agents, 'saveCapability'])    ->name('capabilities.save');
            Route::delete('/capabilities/{id}',         [$agents, 'destroyCapability']) ->whereNumber('id')->name('capabilities.destroy');
        });
    });

    // /image-host — mag-upload ng picture, makakuha ng PUBLIC image URL (para sa image_url, BotCake, atbp.)
    Route::get ('/image-host',        [\App\Http\Controllers\ImageHostController::class, 'index'])  ->name('image.host.index');
    Route::post('/image-host/upload', [\App\Http\Controllers\ImageHostController::class, 'upload']) ->middleware('throttle:60,1')->name('image.host.upload');
    Route::post('/image-host/delete', [\App\Http\Controllers\ImageHostController::class, 'destroy'])->middleware('throttle:60,1')->name('image.host.delete');

    // Daily HOLD snapshots (units per item) — for /owner/private history + manual test.
    Route::get ('/jnt/hold-snapshots',     [\App\Http\Controllers\ItemHoldSnapshotController::class, 'index'])->name('jnt.hold-snapshots');
    Route::post('/jnt/hold-snapshots/run', [\App\Http\Controllers\ItemHoldSnapshotController::class, 'runNow'])->name('jnt.hold-snapshots.run');
    Route::get ('/jnt/hold-snapshots/schedule', [\App\Http\Controllers\ItemHoldSnapshotController::class, 'scheduleEdit'])->name('jnt.hold-snapshots.schedule');
    Route::post('/jnt/hold-snapshots/schedule', [\App\Http\Controllers\ItemHoldSnapshotController::class, 'scheduleUpdate'])->name('jnt.hold-snapshots.schedule.update');

    // ── Supply Finance (CEO + Marketing-OIC) — suppliers, orders (PO) na may
    //    lifecycle ordered→delivered→counted(=stock-in), partial payments + resibo.
    Route::get   ('/finance/supply',                       [\App\Http\Controllers\SupplyFinanceController::class, 'index'])        ->name('finance.supply.index');
    Route::get   ('/finance/supply/{supplier}',            [\App\Http\Controllers\SupplyFinanceController::class, 'show'])         ->whereNumber('supplier')->name('finance.supply.show');
    // Spec 365: the other top tabs (Transactions is the index). Who may open each: SupplyAccess in the controller.
    Route::get   ('/finance/supply/suppliers',             [\App\Http\Controllers\SupplyFinanceController::class, 'suppliers'])    ->name('finance.supply.suppliers');
    Route::get   ('/finance/supply/stock-in',              [\App\Http\Controllers\SupplyFinanceController::class, 'stockIn'])      ->name('finance.supply.stock-in');
    Route::get   ('/finance/supply/settings',              [\App\Http\Controllers\SupplyFinanceController::class, 'settings'])     ->name('finance.supply.settings');
    // suppliers
    Route::post  ('/finance/supply/suppliers',             [\App\Http\Controllers\SupplyFinanceController::class, 'storeSupplier'])->name('finance.supply.suppliers.store');
    Route::put   ('/finance/supply/suppliers/{supplier}',  [\App\Http\Controllers\SupplyFinanceController::class, 'updateSupplier'])->whereNumber('supplier')->name('finance.supply.suppliers.update');
    // orders (PO)
    Route::post  ('/finance/supply/orders',                [\App\Http\Controllers\SupplyFinanceController::class, 'storeOrder'])   ->name('finance.supply.orders.store');
    Route::put   ('/finance/supply/orders/{order}',        [\App\Http\Controllers\SupplyFinanceController::class, 'updateOrder'])  ->whereNumber('order')->name('finance.supply.orders.update');
    Route::post  ('/finance/supply/orders/{order}/deliver',[\App\Http\Controllers\SupplyFinanceController::class, 'markDelivered'])->whereNumber('order')->name('finance.supply.orders.deliver');
    Route::post  ('/finance/supply/orders/{order}/count',  [\App\Http\Controllers\SupplyFinanceController::class, 'saveCount'])     ->whereNumber('order')->name('finance.supply.orders.count');
    Route::delete('/finance/supply/orders/{order}',        [\App\Http\Controllers\SupplyFinanceController::class, 'deleteOrder'])   ->whereNumber('order')->name('finance.supply.orders.delete');
    // Spec 364: per-user access, change log, delivery report files, restore. Who may call each: SupplyAccess in the controller.
    Route::get   ('/finance/supply/log',                    [\App\Http\Controllers\SupplyFinanceController::class, 'log'])            ->name('finance.supply.log');
    Route::post  ('/finance/supply/orders/{order}/files',   [\App\Http\Controllers\SupplyFinanceController::class, 'storeOrderFiles'])->whereNumber('order')->name('finance.supply.orders.files.store');
    Route::post  ('/finance/supply/orders/{order}/restore', [\App\Http\Controllers\SupplyFinanceController::class, 'restoreOrder'])   ->whereNumber('order')->name('finance.supply.orders.restore');
    Route::post  ('/finance/supply/payments/{payment}/restore', [\App\Http\Controllers\SupplyFinanceController::class, 'restorePayment'])->whereNumber('payment')->name('finance.supply.payments.restore');
    Route::delete('/finance/supply/files/{file}',           [\App\Http\Controllers\SupplyFinanceController::class, 'unlinkFile'])     ->whereNumber('file')->name('finance.supply.files.unlink');
    // Spec 423: pcs/box of an item, from an order's detail (Encode and up; SupplyAccess in the controller).
    Route::post  ('/finance/supply/items/pcs-per-box',     [\App\Http\Controllers\SupplyFinanceController::class, 'savePcsPerBox'])  ->name('finance.supply.items.pcs');
    Route::post  ('/finance/supply/access',                 [\App\Http\Controllers\SupplyFinanceController::class, 'storeAccess'])    ->name('finance.supply.access.store');
    Route::delete('/finance/supply/access/{user}',          [\App\Http\Controllers\SupplyFinanceController::class, 'destroyAccess'])  ->whereNumber('user')->name('finance.supply.access.destroy');
    // ── Playbook (Problem & Solution) — CEO + Marketing-OIC + Marketing ──
    Route::get   ('/playbook',                   [\App\Http\Controllers\PlaybookController::class, 'index'])  ->name('playbook.index');
    Route::get   ('/playbook/create',            [\App\Http\Controllers\PlaybookController::class, 'create']) ->name('playbook.create');
    Route::post  ('/playbook',                   [\App\Http\Controllers\PlaybookController::class, 'store'])  ->name('playbook.store');
    Route::get   ('/playbook/{problem}',         [\App\Http\Controllers\PlaybookController::class, 'show'])   ->whereNumber('problem')->name('playbook.show');
    Route::get   ('/playbook/{problem}/edit',    [\App\Http\Controllers\PlaybookController::class, 'edit'])   ->whereNumber('problem')->name('playbook.edit');
    Route::put   ('/playbook/{problem}',         [\App\Http\Controllers\PlaybookController::class, 'update']) ->whereNumber('problem')->name('playbook.update');
    Route::delete('/playbook/{problem}',         [\App\Http\Controllers\PlaybookController::class, 'destroy'])->whereNumber('problem')->name('playbook.destroy');
    Route::post  ('/playbook/{problem}/checklist',  [\App\Http\Controllers\PlaybookController::class, 'updateChecklist'])->whereNumber('problem')->name('playbook.checklist');
    Route::post  ('/playbook/{problem}/recurrence', [\App\Http\Controllers\PlaybookController::class, 'addRecurrence'])  ->whereNumber('problem')->name('playbook.recurrence');

    // payments
    Route::post  ('/finance/supply/payments',              [\App\Http\Controllers\SupplyFinanceController::class, 'storePayment'])  ->name('finance.supply.payments.store');
    Route::put   ('/finance/supply/payments/{payment}',     [\App\Http\Controllers\SupplyFinanceController::class, 'updatePayment']) ->whereNumber('payment')->name('finance.supply.payments.update');
    Route::delete('/finance/supply/payments/{payment}',    [\App\Http\Controllers\SupplyFinanceController::class, 'deletePayment']) ->whereNumber('payment')->name('finance.supply.payments.delete');
    Route::get('/jnt/supply', [\App\Http\Controllers\JntSupplyController::class, 'index'])->name('jnt.supply');
    Route::get('/jnt/supply/config', [\App\Http\Controllers\JntSupplyController::class, 'config'])->name('jnt.supply.config');
    Route::post('/jnt/supply/settings', [\App\Http\Controllers\JntSupplyController::class, 'saveSettings'])->name('jnt.supply.settings');
    Route::post('/jnt/supply/class-thresholds', [\App\Http\Controllers\JntSupplyController::class, 'saveClassThresholds'])->name('jnt.supply.class-thresholds');
    Route::post('/jnt/supply/setting-kv', [\App\Http\Controllers\JntSupplyController::class, 'saveSupplySetting'])->name('jnt.supply.setting-kv');
    Route::post('/jnt/supply/class-rules',         [\App\Http\Controllers\JntSupplyController::class, 'createClassRule'])->name('jnt.supply.rules.create');
    Route::put ('/jnt/supply/class-rules/{id}',    [\App\Http\Controllers\JntSupplyController::class, 'updateClassRule'])->name('jnt.supply.rules.update');
    Route::delete('/jnt/supply/class-rules/{id}',  [\App\Http\Controllers\JntSupplyController::class, 'deleteClassRule'])->name('jnt.supply.rules.delete');
    Route::post('/jnt/supply/class-rules/reorder', [\App\Http\Controllers\JntSupplyController::class, 'reorderClassRules'])->name('jnt.supply.rules.reorder');

    // Excluded multi-item pages (CEO only) — affects Proj Profit% only
    Route::get   ('/jnt/supply/excluded-pages',      [\App\Http\Controllers\JntSupplyController::class, 'excludedPagesIndex' ])->name('jnt.supply.excluded.index');
    Route::post  ('/jnt/supply/excluded-pages',      [\App\Http\Controllers\JntSupplyController::class, 'storeExcludedPage'  ])->name('jnt.supply.excluded.store');
    Route::delete('/jnt/supply/excluded-pages/{id}', [\App\Http\Controllers\JntSupplyController::class, 'destroyExcludedPage'])->name('jnt.supply.excluded.destroy');

    // Global DataTables state (column order / sort / filters) — shared across
    // all accounts & devices via app_settings KV.
    Route::get   ('/jnt/supply/table-state', [\App\Http\Controllers\JntSupplyController::class, 'getTableState'  ])->name('jnt.supply.table-state.get');
    Route::post  ('/jnt/supply/table-state', [\App\Http\Controllers\JntSupplyController::class, 'saveTableState' ])->name('jnt.supply.table-state.save');
    Route::delete('/jnt/supply/table-state', [\App\Http\Controllers\JntSupplyController::class, 'resetTableState'])->name('jnt.supply.table-state.reset');

    // Days-Last-Order color rules (CEO only) — JSON list of {op,value,color,label,bold}.
    Route::post  ('/jnt/supply/dlo-color-rules', [\App\Http\Controllers\JntSupplyController::class, 'saveDloColorRules'])->name('jnt.supply.dlo-color-rules.save');

    // ── macro_output filtered export (CEO only) ──────────────────────────
    Route::get ('/macro/export',           [\App\Http\Controllers\MacroExportController::class, 'index'])   ->name('macro.export');
    Route::post('/macro/export/count',     [\App\Http\Controllers\MacroExportController::class, 'count'])   ->name('macro.export.count');
    Route::post('/macro/export/download',  [\App\Http\Controllers\MacroExportController::class, 'download'])->name('macro.export.download');

    // ── Column settings (CEO only) — manages visibility/order para sa
    //    /owner/private at /ads_manager/campaigns tables. One page, two
    //    sections; saved globally to app_settings KV.
    // Standalone Profit Calculator (CEO only) — quick what-if tool, no DB.
    Route::get('/profit-calculator', function () {
        $roleRaw  = \Illuminate\Support\Facades\Auth::user()?->employeeProfile?->role ?? '';
        $roleNorm = preg_replace('/\s+/u', ' ', trim((string) $roleRaw));
        $isCEO    = \App\Support\AccountRoles::isCeoOrOwner($roleNorm);
        if (!$isCEO) abort(404);
        return view('profit_calculator');
    })->name('profit-calculator');

    Route::get ('/owner/nav-settings',  [\App\Http\Controllers\NavSettingsController::class, 'index'])->name('owner.nav-settings');
    Route::post('/owner/nav-settings',  [\App\Http\Controllers\NavSettingsController::class, 'save'])->name('owner.nav-settings.save');
    Route::post('/owner/nav-settings/reset', [\App\Http\Controllers\NavSettingsController::class, 'reset'])->name('owner.nav-settings.reset');
    Route::post('/owner/nav-settings/add-route', [\App\Http\Controllers\NavSettingsController::class, 'addRoute'])->name('owner.nav-settings.add-route');
    Route::post('/nav/view-as',         [\App\Http\Controllers\NavSettingsController::class, 'setViewAs'])->name('nav.view-as');
    // Spec 294: who each page would block (CEO only, checked in the controller).
    Route::get ('/owner/access-report', [\App\Http\Controllers\AccessReportController::class, 'index'])->name('owner.access-report');
    // Sidebar pins (spec 295): the signed-in person's own, at most six. JSON from the sidebar.
    Route::post('/nav/pins',            [\App\Http\Controllers\NavPinsController::class, 'update'])->name('nav.pins');
    Route::get ('/owner/column-settings',                [\App\Http\Controllers\OwnerColumnSettingsController::class, 'index'])           ->name('owner.column-settings');
    Route::get ('/owner/column-settings/owner-private',  [\App\Http\Controllers\OwnerColumnSettingsController::class, 'sectionOwnerPrivate'])->name('owner.column-settings.owner-private');
    Route::get ('/owner/column-settings/campaigns',      [\App\Http\Controllers\OwnerColumnSettingsController::class, 'sectionCampaigns'])    ->name('owner.column-settings.campaigns');
    Route::get ('/owner/column-settings/daily-summary',  [\App\Http\Controllers\OwnerColumnSettingsController::class, 'sectionDailySummary'])->name('owner.column-settings.daily-summary');
    Route::get ('/owner/column-settings/breakdown',      [\App\Http\Controllers\OwnerColumnSettingsController::class, 'sectionBreakdown'])  ->name('owner.column-settings.breakdown');
    Route::post('/owner/column-settings/save',           [\App\Http\Controllers\OwnerColumnSettingsController::class, 'save' ])           ->name('owner.column-settings.save');
    Route::post('/owner/column-settings/breakeven-pct',  [\App\Http\Controllers\OwnerColumnSettingsController::class, 'saveBreakevenPct'])->name('owner.column-settings.breakeven-pct');
    Route::post('/owner/column-settings/col-format',     [\App\Http\Controllers\OwnerColumnSettingsController::class, 'saveColFormat'])   ->name('owner.column-settings.col-format');
    Route::post('/owner/column-settings/{table}/save-as-default',  [\App\Http\Controllers\OwnerColumnSettingsController::class, 'saveAsDefault'])  ->name('owner.column-settings.save-as-default');
    Route::post('/owner/column-settings/{table}/reset-to-default', [\App\Http\Controllers\OwnerColumnSettingsController::class, 'resetToDefault']) ->name('owner.column-settings.reset-to-default');


    // ✅ Validation Lists (CEO, Marketing, Marketing OIC)
    Route::get('/validation-lists', [ValidationListController::class, 'index'])->name('validation-lists.index');

    // Phone Whitelist API
    Route::get('/validation-lists/phone/data', [ValidationListController::class, 'phoneData'])->name('validation-lists.phone.data');
    Route::post('/validation-lists/phone', [ValidationListController::class, 'phoneStore'])->name('validation-lists.phone.store');
    Route::delete('/validation-lists/phone/{phone}', [ValidationListController::class, 'phoneDestroy'])->name('validation-lists.phone.destroy');

    // FB Name Blacklist API
    Route::get('/validation-lists/fbname/data', [ValidationListController::class, 'fbnameData'])->name('validation-lists.fbname.data');
    Route::post('/validation-lists/fbname', [ValidationListController::class, 'fbnameStore'])->name('validation-lists.fbname.store');
    Route::delete('/validation-lists/fbname/{fbname}', [ValidationListController::class, 'fbnameDestroy'])->name('validation-lists.fbname.destroy');

    // Keyword Blacklist API
    Route::get('/validation-lists/keyword/data', [ValidationListController::class, 'keywordData'])->name('validation-lists.keyword.data');
    Route::post('/validation-lists/keyword', [ValidationListController::class, 'keywordStore'])->name('validation-lists.keyword.store');
    Route::delete('/validation-lists/keyword/{keyword}', [ValidationListController::class, 'keywordDestroy'])->name('validation-lists.keyword.destroy');

    Route::get('/validation-lists/address-keyword/data', [ValidationListController::class, 'addressKeywordData'])->name('validation-lists.address-keyword.data');
    Route::post('/validation-lists/address-keyword', [ValidationListController::class, 'addressKeywordStore'])->name('validation-lists.address-keyword.store');
    Route::delete('/validation-lists/address-keyword/{addressKeyword}', [ValidationListController::class, 'addressKeywordDestroy'])->name('validation-lists.address-keyword.destroy');

    // Redirect old phone-whitelist URL
    Route::get('/phone-whitelist', fn() => redirect()->route('validation-lists.index'));

    // ✅ Finance (CEO only)
    Route::get('/finance', [FinanceController::class, 'index'])->name('finance.index');
    Route::get('/finance/dashboard', [FinanceController::class, 'dashboardData'])->name('finance.dashboard');
    Route::get('/finance/transactions', [FinanceController::class, 'transactionsData'])->name('finance.transactions');
    Route::post('/finance/transactions', [FinanceController::class, 'storeTransaction'])->name('finance.transactions.store');
    Route::put('/finance/transactions/{transaction}', [FinanceController::class, 'updateTransaction'])->name('finance.transactions.update');
    Route::delete('/finance/transactions/{transaction}', [FinanceController::class, 'destroyTransaction'])->name('finance.transactions.destroy');
    Route::get('/finance/categories', [FinanceController::class, 'categoriesData'])->name('finance.categories');
    Route::post('/finance/categories', [FinanceController::class, 'storeCategory'])->name('finance.categories.store');
    Route::delete('/finance/categories/{category}', [FinanceController::class, 'destroyCategory'])->name('finance.categories.destroy');

    // ✅ Misc
    Route::view('/rts', 'rts');
    Route::get('/phpinfo', fn () => phpinfo());
});

// ✅ Likha Chat (spec 296): ang Messenger ng team. Naka-login lang (walang allowed_ip): sa phone nag-uusap ang staff.
//    Bawat route na may {conversation} ay tumitingin sa membership o CEO sa controller, pati ang poll at ang file.
Route::middleware(['web', 'auth'])->prefix('chat')->name('chat.')->group(function () {
    $chat  = \App\Http\Controllers\ChatController::class;
    $group = \App\Http\Controllers\ChatGroupController::class;

    Route::get   ('/',                                         [$chat, 'index'])        ->name('index');
    Route::get   ('/conversations',                            [$chat, 'conversations'])->name('conversations');
    Route::get   ('/people',                                   [$chat, 'people'])       ->name('people');
    Route::get   ('/unread',                                   [$chat, 'unread'])       ->name('unread');
    Route::get   ('/poll',                                     [$chat, 'poll'])         ->middleware('throttle:120,1')->name('poll');
    Route::post  ('/direct',                                   [$chat, 'direct'])       ->middleware('throttle:60,1')->name('direct');
    Route::post  ('/groups',                                   [$group, 'store'])       ->middleware('throttle:30,1')->name('groups.store');
    Route::get   ('/{conversation}',                           [$chat, 'show'])         ->whereNumber('conversation')->name('show');
    Route::patch ('/{conversation}',                           [$group, 'rename'])      ->whereNumber('conversation')->name('rename');
    Route::post  ('/{conversation}/messages',                  [$chat, 'send'])         ->whereNumber('conversation')->middleware('throttle:60,1')->name('send');
    Route::delete('/{conversation}/messages/{message}',        [$chat, 'remove'])       ->whereNumber(['conversation', 'message'])->name('remove');
    Route::get   ('/{conversation}/messages/{message}/files/{index}', [$chat, 'file'])  ->whereNumber(['conversation', 'message', 'index'])->name('file');
    Route::post  ('/{conversation}/read',                      [$chat, 'read'])         ->whereNumber('conversation')->name('read');
    Route::post  ('/{conversation}/members',                   [$group, 'addMembers'])  ->whereNumber('conversation')->name('members.add');
    Route::delete('/{conversation}/members/{user}',            [$group, 'removeMember'])->whereNumber(['conversation', 'user'])->name('members.remove');
    Route::post  ('/{conversation}/leave',                     [$group, 'leave'])       ->whereNumber('conversation')->name('leave');
    Route::post  ('/{conversation}/join',                      [$group, 'join'])        ->whereNumber('conversation')->name('join');

    // Spec 300 (gaya ng Messenger): reactions, edit, typing, mute, search, voice. Membership (o CEO) sa controller.
    $msgr = \App\Http\Controllers\ChatMessengerController::class;
    Route::get   ('/search',                                   [$msgr, 'search'])       ->middleware('throttle:60,1')->name('search');
    Route::post  ('/{conversation}/messages/{message}/reactions', [$msgr, 'react'])     ->whereNumber(['conversation', 'message'])->middleware('throttle:120,1')->name('react');
    Route::patch ('/{conversation}/messages/{message}',        [$msgr, 'edit'])         ->whereNumber(['conversation', 'message'])->middleware('throttle:60,1')->name('edit');
    Route::post  ('/{conversation}/typing',                    [$msgr, 'typing'])       ->whereNumber('conversation')->middleware('throttle:60,1')->name('typing');
    Route::post  ('/{conversation}/mute',                      [$msgr, 'mute'])         ->whereNumber('conversation')->middleware('throttle:30,1')->name('mute');
    Route::post  ('/{conversation}/voice',                     [$msgr, 'voice'])        ->whereNumber('conversation')->middleware('throttle:30,1')->name('voice.store');
    Route::get   ('/{conversation}/messages/{message}/voice',  [$msgr, 'voiceFile'])    ->whereNumber(['conversation', 'message'])->name('voice');

    // Spec 308: alerts sa device na ito kahit sarado ang Likha (web push). Sariling mga device lang.
    $push = \App\Http\Controllers\ChatPushController::class;
    Route::get   ('/push',                                     [$push, 'index'])        ->middleware('throttle:60,1')->name('push.index');
    Route::post  ('/push',                                     [$push, 'store'])        ->middleware('throttle:20,1')->name('push.store');
    Route::delete('/push',                                     [$push, 'destroy'])      ->middleware('throttle:20,1')->name('push.destroy');
});

// Spec 412: the Booking calendar and its setup, for an Appointments company (amendment 412-1). BookingDesk decides who
// sees and changes what (the permission map of /bookings; setup writes CEO/Owner only); JSON for the page's actions.
Route::middleware(['auth', 'allowed_ip'])->prefix('bookings')->controller(\App\Http\Controllers\BookingsController::class)->name('bookings')->group(function () {
    Route::get('/', 'index');
    Route::get('/setup', 'setup')->name('.setup');
    Route::get('/data/calendar', 'calendar')->middleware('throttle:240,1,bookings-read')->name('.calendar');
    Route::get('/data/day', 'day')->middleware('throttle:240,1,bookings-read')->name('.day');
    Route::get('/data/open-times', 'openTimes')->middleware('throttle:240,1,bookings-read')->name('.open-times');
    Route::get('/data/setup', 'setupData')->middleware('throttle:240,1,bookings-read')->name('.setup-data');
    Route::post('/appointments', 'create')->middleware('throttle:60,1,bookings-write')->name('.create');
    Route::patch('/appointments/{id}', 'patch')->whereNumber('id')->middleware('throttle:120,1,bookings-write')->name('.patch');
    Route::post('/blocks', 'block')->middleware('throttle:60,1,bookings-write')->name('.block'); // spec 444: block a staff member's time
    Route::put('/setup/services', 'services')->middleware('throttle:60,1,bookings-setup')->name('.services');
    Route::put('/setup/staff', 'staff')->middleware('throttle:60,1,bookings-setup')->name('.staff');
    Route::put('/setup/staff/{id}/hours', 'hours')->whereNumber('id')->middleware('throttle:60,1,bookings-setup')->name('.hours');
    Route::put('/setup/settings', 'settings')->middleware('throttle:60,1,bookings-setup')->name('.settings');
    Route::post('/setup/business-type', 'businessType')->middleware('throttle:20,1,bookings-setup')->name('.business-type');
    Route::post('/setup/flow', 'flow')->middleware('throttle:10,1,bookings-setup')->name('.flow');
});
// Spec 445: Raw data, Calendar fields and Preview JSON of a page (BookingRawController; Preview JSON never writes).
Route::middleware(['auth', 'allowed_ip'])->prefix('bookings/raw')->controller(\App\Http\Controllers\BookingRawController::class)->name('bookings.raw')->group(function () {
    Route::get('/', 'index')->middleware('throttle:120,1,bookings-raw');
    Route::post('/fields', 'saveFields')->middleware('throttle:30,1,bookings-raw-fields')->name('.fields');
    Route::post('/preview', 'preview')->middleware('throttle:30,1,bookings-raw-json')->name('.preview');
});
// Spec 446: the desk's views (Day, List, Needs attention, Available slots), read only; the same read throttle as the calendar.
Route::middleware(['auth', 'allowed_ip', 'throttle:240,1,bookings-read'])->prefix('bookings/data')->controller(\App\Http\Controllers\BookingDeskViewsController::class)->name('bookings.views')->group(function () {
    Route::get('/schedule', 'schedule')->name('.schedule');
    Route::get('/list', 'list')->name('.list');
    Route::get('/attention', 'attention')->name('.attention');
    Route::get('/slots', 'slots')->name('.slots');
});