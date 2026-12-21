<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;
use App\Models\AppSetting;
use App\Models\NightRunStep;
use App\Support\NightRunSettings;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Daily HOLD snapshot — kino-capture ang KAHAPON (default sa command).
// Ang ORAS ay EDITABLE sa UI (/jnt/hold-snapshots/schedule) — naka-store sa
// app_settings['hold_snapshot_time'] (HH:MM, Asia/Manila). Default 06:00.
// Binabasa kada `schedule:run` kaya agad na-pipick-up ang pagbabago (mabilis i-debug).
// Tatakbo LANG kung naka-setup ang `php artisan schedule:run` sa server crontab.
$holdSnapshotTime = '06:00';
try {
    if (Schema::hasTable('app_settings')) {
        $t = AppSetting::get('hold_snapshot_time', '06:00');
        if (is_string($t) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) {
            $holdSnapshotTime = $t;
        }
    }
} catch (\Throwable $e) {
    // DB di available sa ibang artisan command (hal. fresh migrate) — fallback 06:00.
}

Schedule::command('holds:snapshot')
    ->timezone('Asia/Manila')
    ->dailyAt($holdSnapshotTime)
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/holds-snapshot.log')); // file log ng cron output

// Night run — macro at Likha import sa oras 1 at oras 2 (default 01:00 at 02:00, Asia/Manila).
// Ang mga switch at oras ay nasa app_settings (CEO lang), binabasa kada `schedule:run` sa pamamagitan ng
// NightRunSettings: mali ang oras → default; DB di available o walang app_settings → lahat OFF.
// Naka-OFF ang switch → WALANG entry para sa hakbang na iyon (hindi lalabas sa `schedule:list`).
$nightSettings = NightRunSettings::read();

foreach ([1 => $nightSettings['night_import_time_1'], 2 => $nightSettings['night_import_time_2']] as $nightSlot => $nightTime) {
    foreach (['macro', 'likha'] as $nightKind) {
        if (!$nightSettings["night_{$nightKind}_import_enabled"]) {
            continue;
        }

        Schedule::command("night:import {$nightKind} {$nightSlot}")
            ->timezone('Asia/Manila')
            ->dailyAt($nightTime)
            ->withoutOverlapping(30); // 30 min lang ang mutex: ang nag-crash na start ay hindi haharang sa susunod na gabi
    }
}

// Astra night run — tick kada minuto. Naka-schedule kapag naka-ON ang Astra switch, O may Astra step na
// `waiting` o `running` (para ang manual na run na naka-off ang switch ay nababantayan pa rin at natatapos).
$nightAstraActive = false;
try {
    if (!$nightSettings['night_astra_enabled'] && Schema::hasTable('night_run_steps')) {
        $nightAstraActive = NightRunStep::where('kind', 'astra')->whereIn('state', ['waiting', 'running'])->exists();
    }
} catch (\Throwable $e) {
    // DB di available — walang tick.
}

if ($nightSettings['night_astra_enabled'] || $nightAstraActive) {
    Schedule::command('night:astra-tick')
        ->timezone('Asia/Manila')
        ->everyMinute()
        ->withoutOverlapping(5); // 5 min: ang tick na nag-crash ay hindi haharang sa mga susunod nang isang araw
}

// Main item ng bawat page-day (daily_page_primary_item), huling 14 araw — safety net para sa lahat ng
// paraan ng pagbabago ng macro_output rows. 03:50 Manila: pagkatapos ng Astra night step (03:00 hanggang ~03:45).
Schedule::command('supply:refresh-primary-items --last=14')
    ->timezone('Asia/Manila')
    ->dailyAt('03:50')
    ->withoutOverlapping();

// Marketing head (spec 293): AI follow-up drafts para sa late o not_approved na marketing checklist task, bawat 30 minuto
// 9 AM hanggang 9 PM Manila. Walang ginagawang draft hangga't naka-off sa /checklist/ai-followups (off bilang default).
Schedule::command('checklist:ai-followups')
    ->timezone('Asia/Manila')
    ->everyThirtyMinutes()
    ->between('09:00', '21:00')
    ->withoutOverlapping(10) // 10 min: ang takbong nag-crash ay hindi haharang nang matagal
    ->onOneServer();

// Staff activity log: 90 araw lang ang itinatago. 04:20 Manila: pagkatapos ng night step at ng 03:50 refresh.
Schedule::command('staff-events:prune')
    ->timezone('Asia/Manila')
    ->dailyAt('04:20')
    ->withoutOverlapping();

// Chatbot: ang "wait for reply" na lampas na sa skip_after ay nagpapatuloy sa port na skipped.
// Ang tick ay nagpapadala lang ng mga job sa queue na "chatbot" (doon ang padala).
Schedule::command('chatbot:resume-skipped')
    ->everyMinute()
    ->withoutOverlapping(5); // 5 min: ang tick na nag-crash ay hindi haharang nang isang araw

// Chatbot sequences (drip): ang mga due na step ay ipinapadala bilang job sa queue na "chatbot".
Schedule::command('chatbot:sequence-tick')
    ->everyMinute()
    ->withoutOverlapping(5);

// Spec 387: the number of bot reply pools, by how long replies wait. Only with BOTCAKE_REPLY_POOLS_AUTO on (off: no entry, as
// the night-run steps; read on every schedule:run). It writes the number; the botcake:reply-pool shards follow it by
// themselves (supervisor runs the ceiling's number of them).
if (\App\Services\Chatbot\ReplyPoolScale::auto()) {
    Schedule::command('botcake:reply-pool-scale')
        ->everyMinute()
        ->withoutOverlapping(5) // 5 min: a crashed run never blocks the next ones for long
        ->onOneServer();
}

// Chatbot Speed (/chatbot/speed): ang default na view ng ngayon (at ng kahapon kapag oras na) ay kinukuwenta bago ito mag-expire,
// para ang nagbubukas ng page ay hindi naghihintay ng buong kuwenta (mga 12 s sa isang abalang araw). Isang takbo lang sa isang server.
Schedule::command('chatbot:speed-warm')
    ->everyTwoMinutes()
    ->withoutOverlapping(10) // 10 min: ang takbong nag-crash ay hindi haharang nang matagal
    ->onOneServer()
    ->runInBackground(); // ilang segundo: hindi pinaghihintay ang ibang job ng parehong minuto

// Chatbot content check (/chatbot/pages Check: item, presyo, larawan, ad video laban sa orders): naka-queue ang takbo,
// gabi-gabi 02:40 Manila. Ang bago o nabagong value lang ang itinatanong sa AI.
Schedule::command('chatbot:content-check')
    ->timezone('Asia/Manila')
    ->dailyAt('02:40')
    ->withoutOverlapping();

// Spec 377, Promo (AI) of /chatbot/pages: where each page first shows the shipping fee. Daily 03:10 Manila (queued; every
// page with the bot On, ad copy included; same text = no AI call), and every 2 minutes the save sweep, which does nothing
// unless a botfield, an ad group or a flow was saved (debounced, PromoAi::DEBOUNCE).
Schedule::command('chatbot:promo-analyse')
    ->timezone('Asia/Manila')
    ->dailyAt('03:10')
    ->withoutOverlapping();
Schedule::command('chatbot:promo-analyse --changed')
    ->everyTwoMinutes()
    ->withoutOverlapping(\App\Jobs\RunPromoAnalysis::SWEEP_LOCK_MINUTES) // the sweep stops starting AI calls after SWEEP_BUDGET_SECONDS
    ->onOneServer()
    ->runInBackground();

// Chatbot Results (spec 278): ang kopya ng /chatbot/results ay dito binubuo, hindi sa web request. Kada minuto: ang default
// na view kapag lampas 15 minuto na, saka hanggang 3 hiling na walang kopya pa. Isang takbo lang sa isang server.
Schedule::command('chatbot:results-warm')
    ->everyMinute()
    ->withoutOverlapping(30) // 30 min: ang takbong nag-crash ay hindi haharang nang matagal
    ->onOneServer()
    ->runInBackground(); // ilang minuto ang isang takbo: hindi pinaghihintay ang ibang job ng parehong minuto (hal. forbeast-watch)

// Chatbot problems banner (spec 317): ang banner sa itaas ng bawat screen ng Chatbot at Chatblast at ang Bot Health ng echo
// ay dito kinukuwenta, hindi sa web request (ang screen ay nagbabasa lang ng naimbak, 15 minuto). Isang takbo lang sa isang server.
Schedule::command('chatbot:problems-warm')
    ->everyMinute()
    ->withoutOverlapping(15) // 15 min: ang takbong nag-crash ay hindi haharang nang matagal
    ->onOneServer()
    ->runInBackground(); // hindi pinaghihintay ang ibang job ng parehong minuto (hal. forbeast-watch)

// /owner/private (spec 326): ang mga pagbasa bawat araw ng item-summary (orders, ad spend, J&T, projected RTS) ng mga
// range na binuksan ng page ay dito kinukuwenta, hindi sa web request; ang page ay "Calculating…" hanggang handa.
// Kapag walang humiling, walang binabasa at tapos agad (spec 332). Isang takbo lang sa isang server.
Schedule::command('owner-private:warm')
    ->everyMinute()
    ->withoutOverlapping(15) // 15 min: ang takbong nag-crash ay hindi haharang nang matagal
    ->onOneServer()
    ->runInBackground(); // hindi pinaghihintay ang ibang job ng parehong minuto

// Chatbot Results: ang replied_at ng mga padalang hindi naabot ng job ng chat (huling 48 oras).
Schedule::command('chatbot:replied-backfill')
    ->hourlyAt(7)
    ->withoutOverlapping(30);

// Chatblast setup check (flow, field at template ayon sa Setup box ng /chatblast/page-settings): gabi-gabi, 21:30
// Manila, pagkatapos ng In transit window. Ang delivered check ng bagong flow: kada oras sa :45, ang hindi pa kumpirmado lang.
Schedule::command('botcake:setup-check --all')
    ->timezone('Asia/Manila')
    ->dailyAt('21:30')
    ->withoutOverlapping(120)
    ->runInBackground(); // ilang minuto (60 page, 2 tawag kada segundo): hindi pinaghihintay ang ibang 21:30
// Kada 10 minuto sa araw: ang mga page na pinapadalhan ng chatblast lang, para makita agad ang binago o kinopyang flow.
// Wala sa umagang burst (kapareho nito ang Botcake lane ng page). Walang isinusulat kapag walang nagbago.
$setupWindow = config('services.botcake.setup_check_window');
Schedule::command('botcake:setup-check --chatblast')
    ->timezone('Asia/Manila')
    ->everyTenMinutes()
    ->between($setupWindow['from'], $setupWindow['to'])
    ->unlessBetween($setupWindow['skip_from'], $setupWindow['skip_to'])
    ->withoutOverlapping(30)
    ->runInBackground();
// Pagkatapos ng setup check: ang Botcake at Forbeast token ng bawat page sa /chatbot/pages, at ang nawalang chat block
// (page na On at nasa Botcake), para ang Connected at Check ay ayon sa gabing ito.
Schedule::command('chatbot:connections-check')
    ->timezone('Asia/Manila')
    ->dailyAt('22:15')
    ->withoutOverlapping(60)
    ->runInBackground();
Schedule::command('botcake:setup-delivered')
    ->hourlyAt(45)
    ->withoutOverlapping(30);
// Botcake Accounts (spec 272): each saved account token is checked once a day, early morning Manila, before the day's
// work; only the check status changes (page tokens stay the button on /chatbot/botcake-accounts).
Schedule::command('botcake:accounts-check')
    ->timezone('Asia/Manila')
    ->dailyAt('05:10')
    ->withoutOverlapping(30);

// SEND IMAGE setup check (spec 274): once a day, early morning Manila, after the accounts check; one page after another
// on each page's setup lane. Bot images go by the flow only on pages whose stored check is OK.
Schedule::command('botcake:image-flow-check --all')
    ->timezone('Asia/Manila')
    ->dailyAt('05:20')
    ->withoutOverlapping(60)
    ->runInBackground();

// J&T waybill labels kept after booking (spec 269): 14 days only. 04:30 Manila, after the 04:20 and 04:25 prunes.
Schedule::command('jnt:prune-labels')
    ->timezone('Asia/Manila')
    ->dailyAt('04:30')
    ->withoutOverlapping(30);

// Mga chat ng customer mula sa Botcake (/api/botcake/chat): 90 araw lang ang itinatago (isang beses kada araw), at ang
// chatbot_events: 30 araw. Spec 401: kada oras sa :35 (wala sa :10/:15/:20 ng ibang hourly), hanggang 10 minuto kada
// takbo (chatbot.events_prune.budget_seconds), sa background; ang susunod na takbo ang nagtutuloy. Ang mutex ay 60
// minuto: ang takbong nag-crash ay hindi haharang nang lampas isang oras.
Schedule::command('botcake:prune-chats')
    ->timezone('Asia/Manila')
    ->hourlyAt(35)
    ->withoutOverlapping(60)
    ->runInBackground();

// Botcake PSID sheet import: manual na lang (button o botcake:psid-import), dahil galing na sa chats at Botcake API ang PSID.

// Botcake customers mula sa API (mga page na may botcake.page_id at token), saka matching ng orders.
// 01:00 Manila: Lunes hanggang Sabado ang by date (mula sa huling malinis na petsa ng bawat page), Linggo ang 45 araw
// (--full); iisang basa kada gabi. Sa background, para hindi maantala ng mahabang basa ang ibang naka-schedule.
// Tatakbo lang kapag BOTCAKE_SYNC_ENABLED=true. Ang server na walang schedule:run ay gumagamit ng --nightly sa cron.
Schedule::command('botcake:sync-customers')
    ->timezone('Asia/Manila')
    ->cron('0 1 * * 1-6')
    ->when(fn () => (bool) config('services.botcake.sync_enabled'))
    ->withoutOverlapping(720) // 12 oras: ang mutex ng patay na proseso ay hindi haharang sa susunod na gabi
    ->runInBackground();

Schedule::command('botcake:sync-customers --full')
    ->timezone('Asia/Manila')
    ->weeklyOn(0, '01:00')
    ->when(fn () => (bool) config('services.botcake.sync_enabled'))
    ->withoutOverlapping(720) // 12 oras: ang mutex ng patay na proseso ay hindi haharang sa susunod na gabi
    ->runInBackground();

// /chatblast auto mode: ang mga campaign na naka-auto ay binubuo at ipinapadala sa kanilang oras ng padala (Manila).
// Kada 5 minuto; ang command ang nagpapasya kung oras na (isang beses kada oras kada araw, hanggang 3 oras pagkatapos).
Schedule::command('chatblast:auto')
    ->timezone('Asia/Manila')
    ->everyFiveMinutes()
    ->withoutOverlapping(30);

// Broadcast (spec 263): every minute, the waiting rows of the sending broadcasts go to the chatblast sender under each
// page's hourly cap and the in-flight limit. Does nothing while no broadcast is sending.
Schedule::command('chatblast:broadcast-feed')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground();

// Ang bantay ng Forbeast: kada minuto, ang health check at ang paghahambing ng chat ng bawat page na nasa Forbeast; ang
// pumapalya ay kusang lumilipat sa Botcake (ForbeastWatch). Sa background, para hindi maantala ang ibang naka-schedule.
Schedule::command('chatbot:forbeast-watch')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->runInBackground();

// Spec 273: the CPU steal of this server every 5 minutes (two reads ~5 s apart), for the Problems panel's yellow line.
Schedule::command('server:cpu-steal')
    ->everyFiveMinutes()
    ->withoutOverlapping(5)
    ->runInBackground();

// Ang usage ng chatbot AI papunta sa Forbeast ng bawat page (spec 210): kada minuto, isang job sa queue na "chatbot" (iisa
// lang ang tumatakbo; ang hindi naipadala ay sa susunod). Ang load ng mga page (ChatbotAiLoad) ay sa chatbot:ai-load.
Schedule::job(new \App\Jobs\SendChatbotAiUsage())
    ->everyMinute()
    ->name('chatbot-ai-usage')
    ->withoutOverlapping(10);
Schedule::command('chatbot:ai-load')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground();

// Kusang J&T track-sync (JntAutoTrackSync): kada oras sa :20 Manila (mga 15 minuto pagkatapos ng hourly J&T upload),
// 04:20–23:20 at 02:20. Hanggang 40 minuto; sa background para hindi maantala ang ibang naka-schedule. Ang command ang
// kumukuha ng oras, kaya ang simula mula sa chatblast:auto sa parehong oras ay walang ginagawa. JNT_TRACK_SYNC_AUTO o
// ang toggle sa /jnt/track-sync ang nag-o-on.
// Horizon: ang metrics ng dashboard (kada 5 minuto), kapag nasa Redis na ang chatbot o chatblast queue lang.
Schedule::command('horizon:snapshot')
    ->everyFiveMinutes()
    ->when(fn () => config('queue.chatbot_connection') === 'redis' || config('queue.chatblast_connection') === 'redis');

Schedule::command('jnt:track-sync-auto')
    ->timezone('Asia/Manila')
    ->cron('20 2,4-23 * * *')
    ->withoutOverlapping(60)
    ->runInBackground();

// Projected RTS% (/owner/private, /api/owner/rts-check): ang p(edad) ng RTS ay natututunan mula sa mga order na tapos na
// (huling 8 linggo). 04:40 Manila: tahimik na oras, pagkatapos ng night step at ng mga 03:50–04:25 na trabaho.
Schedule::command('rts:learn')
    ->timezone('Asia/Manila')
    ->dailyAt('04:40')
    ->withoutOverlapping();

// Mira RTS araw-araw: ang tantya ng final RTS ng bawat page+item (gamit ang rate ng 04:40) at ang accuracy ng mga tantya
// 7 at 14 araw na ang nakalipas. 06:00 Manila: malayo sa night Astra step (03:00–03:45), na tinatanggihan din ng command.
// Ligtas ulitin: isang beses lang bawat araw ang bawat page+item.
Schedule::command('rts:daily-estimate')
    ->timezone('Asia/Manila')
    ->dailyAt(\App\Services\AnalystRtsDaily::RUN_AT)
    ->withoutOverlapping(60)
    ->onOneServer();

// Order encode (spec 130): ang paghahambing ng mga shadow na order sa DATABASE row ng sheet, kada 10 minuto. Walang gagawin kung
// walang order na naka-shadow.
Schedule::command('order-encode:compare')
    ->everyTenMinutes()
    ->withoutOverlapping(30);

// Order encode: ang paghahambing ng encode ng mga imported na order sa final na order sa macro_output, kada 15 minuto.
Schedule::command('order-encode:compare-final')
    ->everyFifteenMinutes()
    ->withoutOverlapping(30);

// Spec 211: ang mga padala ng order sa Forbeast na naka-pause (401/403 ng gateway): isang probe kada gateway kada 5 minuto,
// saka ang lahat kapag tinanggap na ang site key. Walang gagawin kung walang naka-pause.
Schedule::command('order-encode:forbeast-resume')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);

// Spec 314: ang mga padala ng order sa TeleSMS na naka-pause (401/403 ng key): isang probe kada 5 minuto, saka ang lahat kapag
// tinanggap na; ang naka-pause na lampas sa 6 oras ay gave_up. Walang gagawin kung walang naka-pause.
Schedule::command('telesms:orders-resume')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);

// Spec 422: the new and changed J&T waybills (from_jnts) to the company's TeleSMS, when its switch is on (default off).
// Its own background process (no queue job): the order feed's queue and this schedule never wait on it.
Schedule::command('telesms:send-waybills')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->runInBackground();

// Order encode: ang natutunang address (address_notes) mula sa mga itinamang at na-deliver na order ng nakaraang 3 araw, 05:30 Manila.
// Ligtas ulitin: bawat order ay isang beses lang nabibilang. Ang buong 60 araw ay manu-mano: order-encode:notes-build --days=60.
Schedule::command('order-encode:notes-build --days=3')
    ->timezone('Asia/Manila')
    ->dailyAt('05:30')
    ->withoutOverlapping(60);

// Meta Ads API → ads_manager_reports: tumatakbo lang kapag naka-on ang write mode (when), at ang command mismo ay sumusulat
// lang kapag naka-on pa rin ito at oras na ng schedule (default 10:00, 15:00, 18:45 Manila; nasa /ads_manager/report, CEO).
// Spec 323: kapag may interval (meta_ads.interval_minutes), isang interval pagkatapos ng simula ng huling sync (Sync now
// o scheduled) ang pumapalit sa mga oras. Ang withoutOverlapping ay Sync::OVERLAP_MINUTES (120): ang sync na hindi
// natapos at mas matanda roon ay hindi na humaharang sa susunod.
Schedule::command('meta-ads:sync --scheduled')
    ->everyMinute()
    ->when(fn () => \App\Services\MetaAds\Sync::writeMode())
    ->withoutOverlapping(\App\Services\MetaAds\Sync::OVERLAP_MINUTES)
    ->runInBackground();

// Spec 288: spend per page per hour (Meta hourly breakdown) for the hourly CPP timeline, every hour at :10 Manila, only
// behind write mode like the sync. A rate limit or block skips that run; the next hour tries again.
Schedule::command('meta-ads:hourly --scheduled')
    ->timezone('Asia/Manila')
    ->hourlyAt(10)
    ->when(fn () => \App\Services\MetaAds\Sync::writeMode())
    ->withoutOverlapping(50)
    ->runInBackground();

// Spec 284: balance, spend cap at status ng bawat ad account (read-only), para sa paalala sa /ads_manager/report. Kada oras;
// walang binabasa kapag walang connection o wala pang 10 minuto ang huling read. Pagkatapos din ng bawat scheduled meta-ads:sync.
Schedule::command('meta-ads:account-health')
    ->hourly()
    ->withoutOverlapping(10)
    ->runInBackground();

// Ads Manager data health: bawat ad account at kung may data kahapon (sync man o upload); itinatabi para sa pulang paalala
// sa /ads_manager/report. Default 12:00 Manila (services.meta_ads.data_health_at), pagkatapos ng mga upload sa umaga.
Schedule::command('ads:data-health --record')
    ->timezone('Asia/Manila')
    ->dailyAt((string) config('services.meta_ads.data_health_at', '12:00'))
    ->withoutOverlapping(30);

// Nexus stock-in (warehouse) → nexus_stock_ins para sa stock sa /item: kada oras sa :10 Manila, kahapon at ngayon
// (ang unang takbo ay mula sa item_stock_start). Walang token = walang tawag (hindi naka-configure).
Schedule::command('nexus:sync-stock')
    ->timezone('Asia/Manila')
    ->hourlyAt(10)
    ->withoutOverlapping(30);
// Araw-araw 02:40 Manila (wala sa :10 ng hourly, para hindi maharang ng lock nito): ang huling 7 araw ulit, para makuha
// ang stock-in na inilagay ng warehouse sa nakaraang petsa.
Schedule::command('nexus:sync-stock --days=7')
    ->timezone('Asia/Manila')
    ->dailyAt('02:40')
    ->withoutOverlapping(60);

// /item stock (Nexus mode): pinapainit ang stock inputs kada 10 minuto, bago lumipas ang 15-minutong cache, para halos
// hindi tamaan ng page ang mabagal na cold na kuwenta. Sa background: ilang segundo ang isang cold na kuwenta.
// Spec 404: the lock lasts 30 minutes, not 10. A run longer than 10 minutes (on 2026-12-15/16 its order reads alone took
// up to ~20) let the next tick start a second run beside it; now the next tick is skipped until the run ends.
Schedule::command('stock:warm')
    ->timezone('Asia/Manila')
    ->cron('5-59/10 * * * *')   // :05, :15, … — wala sa :10 ng hourly sync
    ->withoutOverlapping(30)
    ->runInBackground();
// Araw-araw 02:55 Manila: kinukuwenta ulit ang huling 7 saradong araw ng shipped at returned (J&T). Hiwalay sa Nexus
// daily pass ng 02:40, para hindi ito malaktawan kapag bumagsak ang Nexus.
Schedule::command('stock:warm --closed-days=7')
    ->timezone('Asia/Manila')
    ->dailyAt('02:55')
    ->withoutOverlapping(30)
    ->runInBackground();
// Spec 408: /jnt/supply's first and last order dates per item, the orders up to the day before yesterday, rebuilt every
// 2 hours (00:25, 02:25, ...) so the page and the bot's read never group every order. Away from :05/:15 (stock:warm).
Schedule::command('supply:warm')
    ->timezone('Asia/Manila')
    ->cron('25 */2 * * *')
    ->withoutOverlapping(30)
    ->runInBackground();
// Spec 409: the bot's checker1-idle-summary read, its default range (the last 7 days) of the whole company, built every
// 10 minutes (:02, :12, ...; away from stock:warm's :05/:15 and supply:warm's :25) and served from that copy.
Schedule::command('checker1:idle-warm')
    ->timezone('Asia/Manila')
    ->cron('2-59/10 * * * *')
    ->withoutOverlapping(15)
    ->runInBackground();
// Spec 455: /summary/overall's default view (the last 30 days, All Pages, as a CEO sees it) computed every 10 minutes
// (:08, :18, ...; away from :02, :05 and :10) for every active company (the command runs each company itself, so no
// per-company entry below), so the page's first open answers from the copy. One run on one server.
Schedule::command('summary:warm')
    ->timezone('Asia/Manila')
    ->cron('8-59/10 * * * *')
    ->withoutOverlapping(15)
    ->onOneServer()
    ->runInBackground();

// Spec 368 (S-368.G), spec 368c D7: the background work whose result belongs to one company runs once more for every
// other ACTIVE company on this server, as that company (--company: its own settings, credentials, item rows and stock
// keys). One loop over Company::forEachActive(): an inactive company (D6) gets no entry, and a company whose entries fail
// to build is logged (COMPANY_RUN_FAILED) without stopping the others. With one active company (today) nothing is added
// and `schedule:list` is unchanged. Every command here must accept --company (RunsForCompany); BackgroundPerCompanyTest
// checks it.
//
// ============================================================================================================
// PER-COMPANY COMMANDS (spec 368c D7). Slices 3 and 4 list here the commands they make per company; each line is the
// command (with its options) and the same schedule as its entry above.
//   #13 (slice 3): order-encode:compare, order-encode:compare-final, order-encode:forbeast-resume,
//                  order-encode:notes-build (address notes per company, D4/#17)
//   368c-5 (slice 3): telesms:orders-resume (its pause and probe are per company)
//   spec 422: telesms:send-waybills (each company's switch, cursor and TeleSMS)
//   #13 (slice 4): jnt:track-sync-auto
//   night:astra-tick: also scheduled while the company has a waiting or running Astra step (as the base entry)
// ============================================================================================================
\App\Support\Company::forEachActive(function (string $company) {
    if ($company === \App\Support\Company::default()) return;
    $co = ' --company=' . $company;
    $as = fn (callable $check) => fn () => \App\Support\Company::as($company, $check);
    $each = fn (string $command, callable $tune) => $tune(Schedule::command($command . $co));

    $time = '06:00';
    try {
        $t = AppSetting::get('hold_snapshot_time', '06:00');
        if (is_string($t) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) $time = $t;
    } catch (\Throwable $e) {
    }
    $each('holds:snapshot', fn ($e) => $e->timezone('Asia/Manila')->dailyAt($time)->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/holds-snapshot.log')));

    $night = NightRunSettings::read();
    foreach ([1 => $night['night_import_time_1'], 2 => $night['night_import_time_2']] as $slot => $at) {
        foreach (['macro', 'likha'] as $kind) {
            if ($night["night_{$kind}_import_enabled"]) {
                $each("night:import {$kind} {$slot}", fn ($e) => $e->timezone('Asia/Manila')->dailyAt($at)->withoutOverlapping(30));
            }
        }
    }
    // Spec 368c #6: like the base entry, a waiting or running Astra step keeps the tick on with the switch off. The loop
    // runs inside Company::runAs, so NightRunStep (a company model) reads this company's steps.
    $astraActive = false;
    try {
        if (!$night['night_astra_enabled'] && Schema::hasTable('night_run_steps')) {
            $astraActive = NightRunStep::where('kind', 'astra')->whereIn('state', ['waiting', 'running'])->exists();
        }
    } catch (\Throwable $e) {
    }
    if ($night['night_astra_enabled'] || $astraActive) $each('night:astra-tick', fn ($e) => $e->timezone('Asia/Manila')->everyMinute()->withoutOverlapping(5));

    $each('supply:refresh-primary-items --last=14', fn ($e) => $e->timezone('Asia/Manila')->dailyAt('03:50')->withoutOverlapping());
    $each('chatbot:ai-load', fn ($e) => $e->everyMinute()->withoutOverlapping(5)->runInBackground());
    $each('rts:learn', fn ($e) => $e->timezone('Asia/Manila')->dailyAt('04:40')->withoutOverlapping());
    // Spec 381 L20: the daily Mira RTS estimate of the company (its own projection and analyst rows), as the base entry.
    $each('rts:daily-estimate', fn ($e) => $e->timezone('Asia/Manila')->dailyAt(\App\Services\AnalystRtsDaily::RUN_AT)->withoutOverlapping(60)->onOneServer());
    $each('meta-ads:sync --scheduled', fn ($e) => $e->everyMinute()->when($as(fn () => \App\Services\MetaAds\Sync::writeMode()))
        ->withoutOverlapping(\App\Services\MetaAds\Sync::OVERLAP_MINUTES)->runInBackground());
    $each('meta-ads:hourly --scheduled', fn ($e) => $e->timezone('Asia/Manila')->hourlyAt(10)->when($as(fn () => \App\Services\MetaAds\Sync::writeMode()))
        ->withoutOverlapping(50)->runInBackground());
    $each('meta-ads:account-health', fn ($e) => $e->hourly()->withoutOverlapping(10)->runInBackground());
    $each('ads:data-health --record', fn ($e) => $e->timezone('Asia/Manila')->dailyAt((string) config('services.meta_ads.data_health_at', '12:00'))->withoutOverlapping(30));
    $each('nexus:sync-stock', fn ($e) => $e->timezone('Asia/Manila')->hourlyAt(10)->withoutOverlapping(30));
    $each('nexus:sync-stock --days=7', fn ($e) => $e->timezone('Asia/Manila')->dailyAt('02:40')->withoutOverlapping(60));
    $each('stock:warm', fn ($e) => $e->timezone('Asia/Manila')->cron('5-59/10 * * * *')->withoutOverlapping(30)->runInBackground()); // spec 404: as the base entry
    $each('stock:warm --closed-days=7', fn ($e) => $e->timezone('Asia/Manila')->dailyAt('02:55')->withoutOverlapping(30)->runInBackground());
    $each('supply:warm', fn ($e) => $e->timezone('Asia/Manila')->cron('25 */2 * * *')->withoutOverlapping(30)->runInBackground()); // spec 408: as the base entry
    $each('checker1:idle-warm', fn ($e) => $e->timezone('Asia/Manila')->cron('2-59/10 * * * *')->withoutOverlapping(15)->runInBackground()); // spec 409: as the base entry

    // ---- PER-COMPANY COMMANDS: #13 and the ones slices 3 and 4 list (keep each on its base entry's schedule) ----
    $each('jnt:track-sync-auto', fn ($e) => $e->timezone('Asia/Manila')->cron('20 2,4-23 * * *')->withoutOverlapping(60)->runInBackground());
    $each('order-encode:compare', fn ($e) => $e->everyTenMinutes()->withoutOverlapping(30));
    $each('order-encode:compare-final', fn ($e) => $e->everyFifteenMinutes()->withoutOverlapping(30));
    $each('order-encode:forbeast-resume', fn ($e) => $e->everyFiveMinutes()->withoutOverlapping(10));
    $each('order-encode:notes-build --days=3', fn ($e) => $e->timezone('Asia/Manila')->dailyAt('05:30')->withoutOverlapping(60));
    $each('telesms:orders-resume', fn ($e) => $e->everyFiveMinutes()->withoutOverlapping(10));
    $each('telesms:send-waybills', fn ($e) => $e->everyFiveMinutes()->withoutOverlapping(10)->runInBackground()); // spec 422
    // ---- end of the per-company commands ----
});

// Spec 412: the Messenger reminders of bookings (Appointments companies), one run at a time. Every minute (amendment 412-3):
// a booking made or moved inside its reminder lead gets its reminder at once, i.e. at the next minute's run.
Schedule::command('bookings:remind')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->runInBackground();