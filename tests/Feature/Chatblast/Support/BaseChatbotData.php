<?php

namespace Tests\Feature\Chatblast\Support;

use App\Http\Controllers\ChatbotController;
use App\Models\PageSetting;
use App\Services\Chatbot\ChatbotPageCheck;
use App\Services\Chatbot\ChatbotProvider;
use App\Services\Chatbot\FacebookName;
use App\Services\Chatbot\ForbeastPageSetup;
use App\Services\Chatbot\ForbeastWatch;
use App\Services\Chatbot\Gateways;
use App\Services\Chatbot\ShopDetails;
use App\Services\ChatbotFields;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 336: the body of ChatbotController::data() of base 2d2a3531, unchanged, as the measure of "the same answer" and of
 * the timer's cost. It runs inside the controller, so it uses the controller's own private methods.
 */
class BaseChatbotData
{
    /**
     * The answer without the two fields of spec 343: secret (a list, in every row) and copy_fields (a list). Everything
     * else keeps its bytes and order. Another answer (an error, or the old code's) comes back as it is.
     * Spec 377 adds two more, taken out the same way: promo (an object, in every row) and promo_reanalyse (a boolean).
     */
    public static function withoutCopyFields(string $json): string
    {
        $data = json_decode($json);
        if (!isset($data->rows) || !property_exists($data, 'copy_fields')) return $json;
        if (json_encode($data) !== $json) throw new \RuntimeException('The answer cannot be read and written back as the same bytes.');
        if (!is_array($data->copy_fields)) throw new \RuntimeException('copy_fields is not a list.');
        unset($data->copy_fields);
        if (property_exists($data, 'promo_reanalyse')) {
            if (!is_bool($data->promo_reanalyse)) throw new \RuntimeException('promo_reanalyse is not a boolean.');
            unset($data->promo_reanalyse);
        }
        foreach ($data->rows as $row) {
            if (!is_array($row->secret)) throw new \RuntimeException('secret is not a list.');
            unset($row->secret);
            if (property_exists($row, 'promo')) {
                if (!is_object($row->promo)) throw new \RuntimeException('promo is not an object.');
                unset($row->promo);
            }
        }

        return json_encode($data);
    }

    public static function data(ChatbotController $controller)
    {
        return (function () {
            $this->checkAccess();
            $columns = $this->fields->columns();
            $pages = $this->pages();

            $byPage = PageSetting::where('active', true)->whereIn('provider', ['botcake', ChatbotFields::PROVIDER])
                ->whereIn('key', array_merge(['page_id', \App\Services\ChatblastSetupCheck::CHECK_KEY, \App\Services\Chatbot\ImageFlow::CHECK_KEY, 'active', 'flow_id', 'provider', Gateways::KEY, ForbeastWatch::KEY], array_column($columns, 'key')))->orderBy('id')->get()
                ->groupBy(fn ($s) => $this->settings->pageKey($s->page_name));
            $stats = $this->chatStats();
            $flowNames = Schema::hasTable('chatbot_flows') ? \App\Models\ChatbotFlow::pluck('name', 'id') : collect();
            // Ang template code ng bawat flow na mayroon (ipinapakita sa FLOW ng page).
            $flowCodes = Schema::hasColumn('chatbot_flows', 'template_code') ? \App\Models\ChatbotFlow::whereNotNull('template_code')->pluck('template_code', 'id') : collect();
            // Ang settings ng lahat ng page sa isang basa (cache, saka isang query para sa wala roon): ang get() kada page sa
            // ibaba ay mula na sa memo, hindi isang basa o query kada page.
            $this->settings->preload($pages);
            // Ang oras ng huling image check na walang pagbabago (spec 333: sa cache lang), sa isang basa, at ng mga page na may
            // image check lang: walang badge ang iba, at walang basa kung wala kahit isa.
            $imageChecks = app(\App\Services\Chatbot\ImageFlow::class)->lastChecks($byPage->flatten(1)
                ->filter(fn ($s) => $s->provider === 'botcake' && $s->key === \App\Services\Chatbot\ImageFlow::CHECK_KEY)->pluck('page_name')->all());
            // Ang Check: ang naka-cache lang, sa isang basa (ang wala pa ay kinukuha ng page sa /chatbot/check, dalawa nang sabay).
            $check = app(ChatbotPageCheck::class);
            $checks = $check->cachedMany($pages, $check->prints());
            $forbeast = app(ForbeastPageSetup::class);
            $connections = app(\App\Services\Chatbot\ChatbotConnections::class);
            $keywordsOn = $connections->keywordsOnAll();
            $ai = app(\App\Services\Chatbot\ChatbotAiSettings::class);
            $aiSite = \App\Services\Chatbot\ChatbotAiChain::site();
            $adGroups = app(\App\Services\Chatbot\AdGroups::class);
            // Ang naitalang pangalan sa Facebook at ang mga row na may parehong page ID (dalawang query, walang tawag sa labas).
            $facebook = app(FacebookName::class)->overview();
            // Ang mga address ng forbeast gateway (GATEWAY_URLS): ipinapakita lang kapag higit sa isa, kaya pareho ang JSON kung wala.
            $routes = Gateways::routes();
            $apps = count($routes) > 1 ? array_combine(array_keys($routes), array_map(fn ($k) => Gateways::routeLabel($k), array_keys($routes))) : null;

            $rows = [];
            foreach ($pages as $page) {
                $cells = [];
                $pageId = null;
                $active = true;
                $flowId = null;
                $provider = ChatbotProvider::BOTCAKE;
                $providerRow = $autoSwitch = $gatewayRow = null;
                $forbeastBy = []; // botfield key => sino sa Forbeast ang huling sumulat ng kasalukuyang value
                $imageFlow = null; // spec 274: the stored SEND IMAGE check as a badge (no Botcake call)
                $noShipping = null; // spec 271: ang kulang sa shipping status setup ayon sa huling check (naitala; walang tawag sa Botcake)
                foreach ($byPage[$this->settings->pageKey($page)] ?? [] as $s) {
                    if ($s->provider === 'botcake') {
                        if ($s->key === 'page_id') $pageId = (string) $s->plainValue();
                        elseif ($s->key === \App\Services\Chatbot\ImageFlow::CHECK_KEY) $imageFlow = \App\Services\Chatbot\ImageFlow::badge((string) $s->plainValue(), $imageChecks[$this->settings->pageKey($page)] ?? null);
                        elseif ($s->key === \App\Services\ChatblastSetupCheck::CHECK_KEY) {
                            $c = json_decode((string) $s->plainValue(), true);
                            $noShipping = is_array($c) && ($c['ok'] ?? null) === false ? (array_values(array_map('strval', (array) ($c['x'] ?? []))) ?: ['The setup check failed']) : null;
                        }
                        continue;
                    }
                    if ($s->key === 'active') $active = $s->plainValue() !== '0';
                    elseif ($s->key === 'flow_id') $flowId = (int) $s->plainValue();
                    elseif ($s->key === 'provider') {
                        $provider = $s->plainValue() === ChatbotProvider::GATEWAY ? ChatbotProvider::GATEWAY : ChatbotProvider::BOTCAKE;
                        $providerRow = $s;
                    } elseif ($s->key === Gateways::KEY) $gatewayRow = $s;
                    elseif ($s->key === ForbeastWatch::KEY) $autoSwitch = $s;
                    else {
                        $cells[$s->key] = $s->plainValue();
                        if ($s->key !== 'flow' && (string) $s->source !== '') $forbeastBy[$s->key] = (string) $s->source;
                        else unset($forbeastBy[$s->key]);
                    }
                }
                // FLOW: ang flow na talagang nakatali (ayon sa id). Ang lumang text na hindi nakatali ay hiwalay, para
                // makita na hindi ito tumatakbo at mapili ang flow.
                $text = $cells['flow'] ?? null;
                $linked = $flowId ? ($flowNames[$flowId] ?? null) : null;
                if ($linked !== null) $cells['flow'] = $linked; else unset($cells['flow']);
                $cells[ShopDetails::KEY] = ShopDetails::build($page, $cells); // binubuo, ang naka-save ay hindi na binabasa
                $rows[] = [
                    'page' => $page, 'page_id' => $pageId, 'active' => $active, 'provider' => $provider, 'cells' => (object) $cells,
                    // Spec 271: ang mga dahilan kapag ok = false ang huling setup check (ang pulang "No shipping setup"); null kung hindi.
                    'no_shipping_setup' => $noShipping,
                    // Spec 274: how the bot sends images on this page (via flow or send_content, with the reasons); null = never checked.
                    'image_flow' => $imageFlow,
                    // Kusang lumipat sa Botcake, held o ibinalik sa Forbeast (ForbeastWatch), hanggang may magpalit nang mano-mano.
                    'auto_switched' => ForbeastWatch::note($autoSwitch, $providerRow, $provider, $gatewayRow),
                    // Aling gateway ang sumasagot kapag gateway ang provider, at ang mapipili (naka-set up at gumagana ang token ng page).
                    'gateway' => Gateways::active($page), 'gateways' => Gateways::readyFor($page),
                ]
                    // Ang comment permission ng address na dinadaanan ngayon ng comment (ok | no_permission), kapag alam lang, kaya
                    // pareho ang JSON kung wala pa: ang "Walang comment permission" ay label lang, nananatili sa gateway (spec 279).
                    + (($commentSetup = $forbeast->on(Gateways::active($page)))->commentStatus($page) !== null
                        ? ['comment_permission' => $commentSetup->commentStatus($page), 'comment_route' => $commentSetup->commentRoute($page)] : [])
                    + ($apps !== null ? ['gateway_app' => Gateways::route($page),
                    // Ang token ng page kada Meta app (address) ayon sa huling check ng Forbeast; null = hindi pa alam.
                    'route_apps' => $forbeast->apps($page)] : []) + [ // ang address ng forbeast gateway ng page (chatbot.gateway_app)
                    'flow_text' => $linked === null && $text !== null && $text !== '' ? $text : null,
                    'flow_code' => $linked !== null ? ($flowCodes[$flowId] ?? null) : null,
                    // Ang mga value na huling isinulat mula sa Forbeast (ang "via Forbeast" ng cell).
                    'from_forbeast' => (object) $forbeastBy,
                    'last_chat' => $stats['last'][$pageId] ?? null, 'today' => (int) ($stats['today'][$pageId] ?? 0),
                    'check' => $checks[$page] ?? null, 'forbeast' => $forbeast->info($page),
                    // Ang mga kumpletong koneksyon (Connected column at ang Bot na mapipili).
                    'connected' => $connections->connected($page),
                    // Ang huling keyword check ng Botcake (on | none | unknown; null kapag hindi pa nasubok o nasa Forbeast ang page).
                    // Ang unknown matapos ang on ay on pa rin: ang hindi nasagot na basa ay hindi nagtatago ng kilalang problema.
                    'botcake_keywords' => $provider !== ChatbotProvider::GATEWAY && ($k = (string) $this->settings->get($page, 'botcake', 'keywords')) !== ''
                        ? (($keywordsOn[$this->settings->pageKey($page)] ?? null) !== null ? 'on' : strtok($k, ' ')) : null,
                    // Aling AI ang sumasagot (ang override ng page o ang site default).
                    'ai' => $ai->row($page, $aiSite),
                    // Reply values: "page" (Page-based, ang default) o "ad" (Ad-based: ang mga ad group ng page).
                    'reply' => ($adBased = $adGroups->adBased($page)) ? \App\Services\Chatbot\AdGroups::MODE_AD : 'page',
                    // Ad-based lang: ilang bagong ad ang wala pa sa group (ang badge ng nakasarang row; naka-cache, ≤ 5 min).
                    'ad_new' => $adBased ? $adGroups->newUnassigned($page) : null,
                    // Ang pangalan sa Facebook (kapag iba sa pangalan ng row) at ang ibang row na may parehong page ID.
                    'facebook' => $facebook[$this->settings->pageKey($page)] ?? null,
                ];
            }
            // Ang note ng Forbeast kapag low o stopped ang load ng account ng page (spec 210), mula sa cache lang (walang tawag).
            $loads = app(\App\Services\Chatbot\ChatbotAiLoad::class)->shown(array_column(array_map(fn ($r) => ['page' => $r['page'], 'id' => $r['page_id']], $rows), 'id', 'page'));
            foreach ($rows as &$r) $r['ai_load'] = $loads[$r['page']] ?? null;
            unset($r);

            return response()->json(['columns' => $columns, 'rows' => $rows, 'flows' => $this->flowNames(), 'gateway_ready' => ChatbotProvider::gatewayReady(),
                'gateway_labels' => Gateways::LABELS,
                'bots' => \App\Services\Chatbot\ChatbotConnections::bots(), 'ai_site' => $ai->site()]
                // Ang mga address na mapipili (key => pangalan), kapag higit sa isa lang.
                + ($apps !== null ? ['gateway_apps' => $apps] : []));
        })->call($controller);
    }
}
