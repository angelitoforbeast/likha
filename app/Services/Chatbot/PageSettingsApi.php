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
        'upload' => 'POST',
    ];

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
                'list' => [200, $this->screen->summaries()],
                'page' => $this->withPage($params, fn (string $p) => [200, $this->screen->editor($p)]),
                'values' => $this->withPage($params, fn (string $p) => [200, $this->screen->values($p)]),
                'row' => $this->withPage($params, fn (string $p) => [200, $this->screen->row($p)]),
                'save' => $this->withPage($params, fn (string $p) => $this->screen->save($p, $params['changes'] ?? [], $params['flow'] ?? null, (bool) ($params['force'] ?? false))),
                'history' => $this->old('history', ['page_name' => $this->pageName($params), 'key' => self::str($params, 'key')]),
                'preview' => $this->old('preview', ['page_name' => $this->pageName($params)]),
                'changes' => $this->old('changes', array_intersect_key($params, array_flip(['page', 'field', 'user', 'from', 'to', 'p']))),
                'connections' => $this->old('connections', ['page_name' => $this->pageName($params)]),
                'active' => $this->old('active', ['page_name' => $this->pageName($params), 'on' => !empty($params['on']), 'confirm' => !empty($params['confirm'])], 'POST'),
                'provider' => $this->old('provider', ['page_names' => $this->pageNames($params), 'provider' => self::str($params, 'provider'), 'confirm' => !empty($params['confirm'])], 'POST'),
                'cells' => $this->old('cells', ['changes' => $params['changes'] ?? null, 'blanks_empty' => !empty($params['blanks_empty'])], 'POST'),
                'column' => $this->old('column', ['name' => self::str($params, 'name', 100)], 'POST'),
                'ad-groups' => $this->adGroups($params),
                'upload' => $this->withPage($params, fn (string $p) => $this->upload($p, $params)),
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
