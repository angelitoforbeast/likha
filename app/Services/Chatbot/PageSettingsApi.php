<?php

namespace App\Services\Chatbot;

use App\Http\Controllers\ChatbotAdGroupController;
use App\Http\Controllers\ChatbotController;
use App\Support\NavAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Spec 421: the one JSON API of the new /chatbot/pages screens, the same for the site's own screens (session, through
 * /chatbot/pages-api/{action}) and the bot's (signed identity call as the site user, PageSettingsIdentityController).
 * Every action runs as the signed-in person: the rights of the screen (NavAccess /chatblast, the set-up roles for the bot
 * switch and connections) and their pages (ChatbotPageList: the company, and the team while the org chart switch is on).
 *
 * The actions that the old grid already has (history, preview, changes, connections, bot switch, replies via, bulk
 * paste, ad groups) call its controller, so there is one behaviour; the new ones (list, page, values, row, save) are
 * PageSettingsScreen. Answers are [status, json].
 */
class PageSettingsApi
{
    /** action => allowed method */
    public const ACTIONS = [
        'list' => 'GET', 'page' => 'GET', 'values' => 'GET', 'row' => 'GET', 'history' => 'GET', 'preview' => 'GET',
        'changes' => 'GET', 'connections' => 'GET', 'ad-groups' => 'GET',
        'save' => 'POST', 'active' => 'POST', 'provider' => 'POST', 'cells' => 'POST', 'column' => 'POST',
        'upload' => 'POST', 'generate' => 'POST', 'generate-estimate' => 'POST', 'generate-status' => 'GET',
        'paste-map' => 'POST',
        // Spec 458: the history of the page's Pricing (AI) analysis (read only).
        'pricing-history' => 'GET',
    ];

    /** Spec 427: Paste a row asks the AI per person at most this many times a minute (the old grid's paste-map throttle). */
    public const PASTE_MAP_MAX = 30;

    /** The prefix of the old grid's paste-map throttle (routes/web.php, throttle:30,1,chatbot-paste-map). */
    public const PASTE_MAP_LIMITER = 'chatbot-paste-map';

    /** Generate starts per person: at most this many in GENERATE_WINDOW seconds (each one is an AI question). */
    public const GENERATE_MAX = 30;
    public const GENERATE_WINDOW = 600;

    public function __construct(private PageSettingsScreen $screen)
    {
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    public function dispatch(string $action, string $method, array $params): array
    {
        $want = self::ACTIONS[$action] ?? null;
        if ($want === null) return [404, ['error' => 'Not found.']];
        if (strtoupper($method) !== $want) return [405, ['error' => 'Use ' . $want . '.']];
        if (!self::allowed()) return [403, ['error' => "You can't open page settings."]];

        try {
            return match ($action) {
                'list' => [200, $this->screen->summaries($params) + ['generate' => (bool) config('services.chatbot.generate', true)]],
                // Spec 456: the Generate form's offer settings (price modes, the shipping fee steps this company may pick, the variables).
                'page' => $this->withPage($params, fn (string $p) => [200, $this->screen->editor($p) + ['generate' => (bool) config('services.chatbot.generate', true)]]),
                'values' => $this->withPage($params, fn (string $p) => [200, $this->screen->values($p)]),
                'row' => $this->withPage($params, fn (string $p) => [200, $this->screen->row($p)]),
                'save' => $this->withPage($params, fn (string $p) => $this->screen->save($p, $params['changes'] ?? [], $params['flow'] ?? null, (bool) ($params['force'] ?? false), array_key_exists('flow_was', $params) ? (string) ($params['flow_was'] ?? '') : null, $params['page_type'] ?? null, array_key_exists('page_type_was', $params) ? (string) ($params['page_type_was'] ?? '') : null)),
                'history' => $this->old('history', ['page_name' => $this->pageName($params), 'key' => self::str($params, 'key')]),
                'preview' => $this->old('preview', ['page_name' => $this->pageName($params)]),
                'changes' => $this->old('changes', array_intersect_key($params, array_flip(['page', 'field', 'user', 'from', 'to', 'p']))),
                'connections' => $this->old('connections', ['page_name' => $this->pageName($params)]),
                'active' => $this->old('active', ['page_name' => $this->pageName($params), 'on' => !empty($params['on']), 'confirm' => !empty($params['confirm'])], 'POST'),
                'provider' => $this->old('provider', ['page_names' => $this->pageNames($params), 'provider' => self::str($params, 'provider'), 'confirm' => !empty($params['confirm'])], 'POST'),
                'cells' => $this->old('cells', ['changes' => $params['changes'] ?? null, 'blanks_empty' => !empty($params['blanks_empty'])], 'POST'),
                'column' => $this->old('column', ['name' => self::str($params, 'name', 100), 'used_for' => self::str($params, 'used_for', 20), 'change' => !empty($params['change'])], 'POST'),
                'ad-groups' => $this->adGroups($params),
                'pricing-history' => $this->withPage($params, fn (string $p) => [200, PromoAi::history($p)]),
                'paste-map' => $this->pasteMap($params),
                'upload' => $this->withPage($params, fn (string $p) => $this->upload($p, $params)),
                'generate' => $this->withPage($params, fn (string $p) => $this->generate($p, $params)),
                // Spec 456: with the steps this company may pick and the variables of the form (read when the dialog opens, not on
                // every page load).
                'generate-estimate' => $this->withPage($params, fn (string $p) => [200, app(PageGenerate::class)->estimate($p, is_array($params['form'] ?? null) ? $params['form'] : [])
                    + ['generate_offer' => GenerateOffer::client()]]),
                'generate-status' => ($s = app(PageGenerate::class)->status(self::str($params, 'token', 40))) === null ? [404, ['error' => 'This result is gone. Generate again.']] : [200, $s],
            };
        } catch (HttpExceptionInterface $e) {
            return [$e->getStatusCode(), ['error' => match ($e->getStatusCode()) { 403 => "You can't do this.", 404 => 'This page is not on your list.', default => 'This could not be done.' }]];
        }
    }

    /** The screen's right (as the old grid): NavAccess of /chatblast. */
    public static function allowed(): bool
    {
        $raw = Auth::user()?->employeeProfile?->role ?? Auth::user()?->role ?? '';

        return NavAccess::allows(preg_replace('/\s+/u', ' ', trim((string) $raw)), '/chatblast');
    }

    private function withPage(array $params, \Closure $work): array
    {
        $page = $this->screen->find(self::str($params, 'page'));
        if ($page === null) return [404, ['error' => 'This page is not on your list.']];

        return $work($page);
    }

    /** The listed name of the page asked (a page ID or a name), or the text as given (the old action refuses it then). */
    private function pageName(array $params): string
    {
        return $this->screen->find(self::str($params, 'page')) ?? self::str($params, 'page');
    }

    private function pageNames(array $params): array
    {
        $in = $params['pages'] ?? null;
        if (!is_array($in) || count($in) > 500) return [];

        return array_map(fn ($p) => is_scalar($p) ? ($this->screen->find((string) $p) ?? (string) $p) : '', array_values($in));
    }

    /** An action of the old grid's controller, with the same request fields it reads. */
    private function old(string $method, array $input, string $http = 'GET'): array
    {
        $request = Request::create('/chatbot/' . $method, $http, $input);
        $request->setUserResolver(fn () => Auth::user());

        return self::answer(app()->call([app(ChatbotController::class), $method], ['request' => $request]));
    }

    /**
     * Replace of an image field (note 421-3): the picture goes through the site to the Image Host (folder = the page's
     * Meta page ID) and the link comes back for the draft; nothing is saved until Save. The file comes as an upload
     * (the site's own screens) or as base64 `data` with a `name` (the bot's signed JSON call).
     */
    private function upload(string $page, array $params): array
    {
        $key = self::str($params, 'key', 60);
        $field = collect($this->screen->fields())->firstWhere('key', $key);
        if ($field === null || !in_array($field['kind'], ['image', 'images'], true) || empty($field['editable'])) return [422, ['error' => 'This field does not take a picture.']];
        $host = app(ImageHost::class);
        if (!$host->hasKey()) return [422, ['error' => 'Not uploaded: ' . ImageHost::MISSING . '. Ask an admin to set the company\'s Image Host key.', 'code' => 'image_host_key_missing']];
        $folder = ImageHost::folder($this->screen->pageId($page) ?: $page);
        $file = $params['file'] ?? null;
        if ($file instanceof \Illuminate\Http\UploadedFile) {
            $res = $host->uploadFile($file, $folder);
        } else {
            $data = base64_decode(self::str($params, 'data', 15_000_000), true);
            $ext = strtolower(pathinfo(self::str($params, 'name', 200), PATHINFO_EXTENSION));
            if ($data === false || $data === '' || !in_array($ext, ImageHost::TYPES, true) || @getimagesizefromstring($data) === false) return [422, ['error' => 'Use a JPG, PNG, WEBP or GIF picture.']];
            $res = $host->upload($data, 'picture.' . $ext, $folder);
        }
        if (!$res['ok']) return [422, ['error' => $res['error']]];

        return [200, ['url' => $res['url'], 'key' => $key]];
    }

    /** Starts Generate (or Regenerate of some fields) for the page; the token to read its state with. */
    private function generate(string $page, array $params): array
    {
        if (!config('services.chatbot.generate', true)) return [403, ['error' => 'Generate is turned off.']];
        $form = is_array($params['form'] ?? null) ? $params['form'] : [];
        // Spec 424: the page's type decides the form (the product of an Orders page, the business of an Appointments page).
        $type = \App\Support\PageType::of($page);
        if ($errors = PageGenerate::formErrors($form, $type)) return [422, ['error' => $type === \App\Support\BusinessType::APPOINTMENTS ? 'Fill in the business first.' : 'Fill in the product first.', 'errors' => $errors]];
        $only = null;
        if (isset($params['only'])) {
            $plan = app(PageGenerate::class)->plan($page, null);
            $known = array_merge($plan['texts'], $plan['images'], $plan['own_texts'], $plan['own_images'], ['product_name', 'price', 'quantity', 'item_name_in_jnt_dashboard', 'product_photos', 'selling_points', 'who_buys', 'promo', PageGenerate::INPUTS_KEY, ...\App\Services\ChatbotFields::APPOINTMENT_INPUTS]);
            $only = is_array($params['only']) ? array_values(array_filter($params['only'], fn ($k) => is_string($k) && in_array($k, $known, true))) : [];
            if (!$only || count($only) > 60) return [422, ['error' => 'Pick a field that Generate writes.']];
        }
        $key = 'page-generate:' . Auth::id();
        if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($key, self::GENERATE_MAX)) return [429, ['error' => 'Too many Generate runs. Try again in a few minutes.']];
        \Illuminate\Support\Facades\RateLimiter::hit($key, self::GENERATE_WINDOW);

        return [200, ['token' => app(PageGenerate::class)->start($page, $form, $only)]];
    }

    /**
     * Spec 427: Page settings > Paste a row uses the old grid's paste (specs 141/152): the AI's field per cell with the
     * sheet-order guesses, then the Seq order rule, through the old grid's own action. A mapping only, never a value.
     */
    private function pasteMap(array $params): array
    {
        // The old route's own limiter key (throttle:30,1,chatbot-paste-map: the prefix and the user's hashed id), so one
        // person has PASTE_MAP_MAX a minute across the old grid and Page settings.
        $key = self::PASTE_MAP_LIMITER . sha1((string) Auth::id());
        if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($key, self::PASTE_MAP_MAX)) return [429, ['error' => 'Too many pastes. Try again in a minute.']];
        \Illuminate\Support\Facades\RateLimiter::hit($key, 60);

        return $this->old('pasteMap', ['page_name' => $this->pageName($params), 'cells' => $params['cells'] ?? null, 'header' => $params['header'] ?? null,
            'guesses' => $params['guesses'] ?? null], 'POST');
    }

    private function adGroups(array $params): array
    {
        $request = Request::create('/chatbot/ad-groups', 'GET', ['page' => $this->pageName($params)]);
        $request->setUserResolver(fn () => Auth::user());

        return self::answer(app()->call([app(ChatbotAdGroupController::class), 'index'], ['request' => $request]));
    }

    private static function answer(mixed $res): array
    {
        if ($res instanceof JsonResponse) return [$res->getStatusCode(), (array) $res->getData(true)];

        return [500, ['error' => 'This could not be done.']];
    }

    private static function str(array $params, string $key, int $max = 255): string
    {
        $v = $params[$key] ?? '';

        return is_scalar($v) ? mb_substr(trim((string) $v), 0, $max) : '';
    }
}
