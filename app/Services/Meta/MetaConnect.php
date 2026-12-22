<?php

namespace App\Services\Meta;

use App\Models\PageSetting;
use App\Services\Chatbot\ChatbotProvider;
use App\Services\Chatbot\DefaultFlows;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Spec 454 S-02/S-11/S-13: connecting a Facebook page to the server's Meta app, and disconnecting it, as page settings
 * rows only (MetaPages). Connect subscribes the app to the page's webhooks first (every field the site needs); only
 * then are the rows written: the company tag (a new page, as "+ Page"), botcake.page_id when the page has none (the
 * site's Facebook page id, which the rest of the site reads), meta.page_id, the token (encrypted), token_status ok,
 * who connected it, and chatbot.provider meta. A page id another company uses is refused, and so is a new page name
 * another company uses. Reconnecting is the same connect: a new token and status ok.
 */
class MetaConnect
{
    public const USED_BY_OTHER = 'This Facebook page is used by another company on this server.';

    public function __construct(private PageSettings $settings, private GraphClient $graph)
    {
    }

    /** The current company's page with this Facebook page id (botcake.page_id or meta.page_id), null when none; false: another company's. */
    public function owner(string $fbPageId): string|false|null
    {
        $names = PageSetting::whereIn('provider', ['botcake', MetaPages::PROVIDER])->where('key', 'page_id')->where('active', true)
            ->get()->filter(fn ($s) => trim((string) $s->plainValue()) === $fbPageId)->pluck('page_name')->unique()->values();
        foreach ($names as $n) {
            if (Company::ofPage($n) !== Company::current()) return false;
        }

        return $names->first();
    }

    /**
     * @param array{id: string, name: string, access_token: string, manage: bool} $p one page of pagesForUser
     * @return array{ok: bool, page: string, message: string}
     */
    public function connect(array $p, array $fbUser, int $userId): array
    {
        $app = MetaApp::current();
        if (! $app->configured()) return ['ok' => false, 'page' => $p['name'], 'message' => MetaProvider::NOT_SET_UP];
        $owner = $this->owner($p['id']);
        if ($owner === false) return ['ok' => false, 'page' => $p['name'], 'message' => self::USED_BY_OTHER];
        $name = $owner ?? $this->settings->normPage($p['name']);
        $new = $owner === null;
        if ($new && Company::pageNameTaken($name)) return ['ok' => false, 'page' => $name, 'message' => Company::PAGE_NAME_TAKEN];
        if ($new && ($other = trim((string) $this->settings->get($name, 'botcake', 'page_id'))) !== '' && $other !== $p['id']) {
            return ['ok' => false, 'page' => $name, 'message' => 'A page named "' . $name . '" already has another Facebook page ID (' . $other . ').'];
        }
        if (! $p['manage']) return ['ok' => false, 'page' => $name, 'message' => 'You need full control of this page on Facebook to connect it.'];

        try {
            $this->graph->subscribeApp($app, $p['id'], $p['access_token']);
        } catch (GraphException $e) {
            return ['ok' => false, 'page' => $name, 'message' => 'Meta did not subscribe the page to the app: ' . MetaProvider::said(SendFailure::reason($e->metaCode, $e->metaSubcode), $e) . '.'];
        }

        $reconnect = $this->settings->get($name, MetaPages::PROVIDER, 'token') !== null;
        $isNewName = DefaultFlows::isNewPage($name);
        $s = $this->settings;
        $src = MetaPages::SOURCE;
        if ($new && Company::tagOf($name) === null && ! (Company::single() && Company::isDefault())) {
            $s->set($name, Company::PROVIDER, Company::KEY, Company::current(), false, $userId, true);
        }
        if (trim((string) $s->get($name, 'botcake', 'page_id')) === '') $s->set($name, 'botcake', 'page_id', $p['id'], false, $userId, true, $src);
        $s->set($name, MetaPages::PROVIDER, 'page_id', $p['id'], false, $userId, true, $src);
        $s->set($name, MetaPages::PROVIDER, 'token', $p['access_token'], true, $userId, true, $src);
        $s->set($name, MetaPages::PROVIDER, 'token_status', MetaPages::OK, false, $userId, true, $src);
        $s->set($name, MetaPages::PROVIDER, 'connected_by', (string) $userId, false, $userId, true, $src);
        $s->set($name, MetaPages::PROVIDER, 'fb_user', $fbUser['id'], false, $userId, true, $src);
        // The page's way before Meta (gateway or Botcake), so a disconnect puts it back as it was.
        $prev = trim((string) $s->get($name, 'chatbot', 'provider'));
        if ($prev !== '' && $prev !== ChatbotProvider::META) $s->set($name, MetaPages::PROVIDER, 'previous_provider', $prev, false, $userId, true, $src);
        $s->set($name, 'chatbot', 'provider', ChatbotProvider::META, false, $userId, false, $src);
        if ($isNewName) {
            try {
                DefaultFlows::linkNewPage($name, true, $userId);
            } catch (Throwable $e) {
                report($e);
            }
        }
        Log::info('Meta page connected', ['page' => $name, 'page_id' => $p['id'], 'by' => $userId, 'reconnect' => $reconnect]);

        return ['ok' => true, 'page' => $name, 'message' => $reconnect ? 'Reconnected.' : 'Connected: replies now go straight through Meta.'];
    }

    /**
     * Stops the page's webhooks to the app (a failure is only logged), removes its connection rows and puts back the way the
     * page had before it was connected (meta.previous_provider, e.g. gateway).
     */
    public function disconnect(string $page, int $userId): void
    {
        $token = app(MetaPages::class)->token($page);
        $pageId = app(MetaPages::class)->pageId($page);
        if ($token !== '' && $pageId !== '' && MetaApp::on()) {
            try {
                $this->graph->unsubscribeApp(MetaApp::current(), $pageId, $token);
            } catch (GraphException $e) {
                Log::warning('Meta page disconnect: unsubscribe failed', ['page' => $page, 'code' => $e->metaCode]);
            }
        }
        $prev = trim((string) $this->settings->get($page, MetaPages::PROVIDER, 'previous_provider'));
        foreach ($this->settings->pageQuery($page)->where('active', true)->get() as $row) {
            $drop = $row->provider === MetaPages::PROVIDER
                || ($row->provider === 'chatbot' && $row->key === 'provider' && $row->plainValue() === ChatbotProvider::META)
                || ($row->provider === 'botcake' && $row->key === 'page_id' && ($row->source ?? null) === MetaPages::SOURCE);
            if ($drop) $this->settings->deactivate($row, $userId, MetaPages::SOURCE);
        }
        // The way the page had before it was connected (e.g. gateway) comes back; none: Botcake, as with no row.
        if ($prev !== '' && $prev !== ChatbotProvider::META) $this->settings->set($page, 'chatbot', 'provider', $prev, false, $userId, false, MetaPages::SOURCE);
        Log::info('Meta page disconnected', ['page' => $page, 'by' => $userId]);
    }

    /**
     * Spec 454 S-11/S-12: Meta says a Facebook user removed the app (deauthorize) or asked for their data to be deleted:
     * every page token that user gave is removed, on every company's page (the callback is the server's, not a company's),
     * and the pages are marked reconnect_needed. No Meta call. @return list<string> the pages
     */
    public function forget(string $fbUserId): array
    {
        $pages = [];
        foreach (PageSetting::where('provider', MetaPages::PROVIDER)->where('key', 'fb_user')->where('active', true)->get() as $row) {
            if (trim((string) $row->plainValue()) !== $fbUserId) continue;
            $page = (string) $row->page_name;
            Company::runAs(Company::ofPage($page) ?? Company::current(), function () use ($page) {
                foreach ($this->settings->pageQuery($page)->where('provider', MetaPages::PROVIDER)->whereIn('key', ['token', 'fb_user'])->where('active', true)->get() as $r) {
                    $this->settings->deactivate($r, null, 'meta-callback');
                }
                $this->settings->set($page, MetaPages::PROVIDER, 'token_status', MetaPages::RECONNECT, false, null, true, 'meta-callback');
            });
            $pages[] = $page;
        }

        return array_values(array_unique($pages));
    }
}
