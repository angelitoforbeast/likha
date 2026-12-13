<?php

namespace App\Http\Controllers;

use App\Models\BotcakeChat;
use App\Services\Chatbot\ForbeastSite;
use App\Services\Chatbot\Gateways;
use App\Services\Chatbot\PageTransfers;
use App\Support\Company;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/gateway/site/pages/{meta_page_id}/{adopt|export|import|hold|release|activate}: ang Forbeast ang naglilipat ng page sa
 * pagitan ng dalawang partner site (PageTransfers). Pirma: X-Gateway-Signature = sha256=<HMAC-SHA256 ng
 * "<X-Gateway-Timestamp>.<raw body>"> (GET: walang laman ang body) gamit ang FORBEAST_SITE_SECRET, at ang timestamp ay
 * hanggang 300 s ang layo. Walang key o secret = 503 not_linked; anumang mali sa pirma = 401 bad_signature. Ang
 * X-Gateway-Transfer ay ang id ng paglipat (nasa history ng page). Lahat ng galing sa request ay untrusted: text lang.
 * Dalawang gateway: sinusuri ng site secret ng bawat naka-link na gateway (FORBEAST_SITE_SECRET, INCEPXIONBOT_SITE_SECRET),
 * at ang adopt ay isinusulat ang token sa gateway na tumawag. Spec 354: ang adopt na mode "token" ay bagong token lang ng
 * page na nandito na (ang hiningi ng CEO sa "Get a new token from incepxionbot"); ang page na wala dito ay 404.
 *
 * Spec 378: with two or more active companies the secrets checked are those of the company whose address is the request
 * host, else those of every active company (all compared, exactly one company must match). The call then runs as that
 * company, and a Meta page id this server knows must be one of its pages (else 404 unknown_page). With one company the
 * check is today's, unchanged.
 */
class GatewaySiteController extends Controller
{
    private const MAX_SKEW = 300;
    /** 500 customer field na may mahabang value ay kasya. */
    private const MAX_BODY = 16777216;

    /** Ang gateway na pumirma sa request (ang site secret nito ang tumugma). */
    private string $gateway = Gateways::FORBEAST;

    /** Spec 378: the company whose site secret matched; null with one company on the server (today's path). */
    private ?string $company = null;

    /** The raw body, read once by the signature check. */
    private string $raw = '';

    public function __construct(private PageTransfers $transfers)
    {
    }

    /**
     * Every action is checked first (refused()); with two or more companies it then runs as the company that signed
     * (spec 378). Laravel's ControllerDispatcher calls this instead of the action.
     */
    public function callAction(string $method, array $parameters): mixed
    {
        $request = app('request');
        $raw = null;
        if ($refused = $this->refused($request, (string) $request->route('metaPageId'), $raw)) return $refused;
        $this->raw = (string) $raw;
        $run = fn () => $this->{$method}(...array_values($parameters));

        return $this->company === null ? $run() : Company::runAs($this->company, $run);
    }

    public function adopt(Request $request, string $metaPageId): JsonResponse
    {
        $raw = $this->raw;
        $data = json_decode($raw, true);
        $name = is_array($data) && is_string($data['name'] ?? null) ? ForbeastSite::squash($data['name']) : '';
        $token = is_array($data) && is_string($data['token'] ?? null) ? trim($data['token']) : '';
        $mode = is_array($data) ? ($data['mode'] ?? null) : null;
        $actor = is_array($data) && is_string($data['actor'] ?? null) && trim($data['actor']) !== '' ? mb_substr(ForbeastSite::squash($data['actor']), 0, 150) : null;
        $errors = array_filter([
            'name' => $name === '' || mb_strlen($name) > 255 || in_array(mb_strtolower($name), \App\Support\Company::allPages(), true) ? 'The page name is required (at most 255 characters, not "' . \App\Support\Company::allPage() . '").' : null,
            'token' => $token === '' || strlen($token) > 500 ? 'The page token is required.' : null,
            'mode' => !in_array($mode, PageTransfers::ADOPT_MODES, true) ? 'The mode is take, transfer or token.' : null,
        ]);
        if ($errors) return self::json(PageTransfers::invalid($errors));

        return self::json($this->transfers->adopt($metaPageId, $name, $token, $mode, $this->transfer($request), $actor, $this->gateway));
    }

    public function export(Request $request, string $metaPageId): JsonResponse
    {
        $page = $this->transfers->page($metaPageId);
        if ($page === null) return self::json(PageTransfers::error(404, 'unknown_page', 'This page is not on this site.'));
        $part = (string) $request->query('part');
        $cursor = (string) $request->query('cursor', '');
        $since = $request->query('since');
        $local = $since === null ? null : PageTransfers::localTime($since);
        $errors = array_filter([
            'part' => !in_array($part, PageTransfers::PARTS, true) ? 'The part is values, fields or sequences.' : null,
            'cursor' => $cursor !== '' && !preg_match('/^\d{1,19}$/', $cursor) ? 'Use the "next" of the previous answer.' : null,
            'since' => $since !== null && $local === null ? 'Use an ISO 8601 time.' : null,
        ]);
        if ($errors) return self::json(PageTransfers::invalid($errors));

        return self::json($this->transfers->export($page, $metaPageId, $part, (int) $cursor, $local));
    }

    public function import(Request $request, string $metaPageId): JsonResponse
    {
        $raw = $this->raw;
        $part = (string) $request->query('part');
        $data = json_decode($raw, true);
        $items = is_array($data) ? ($data['items'] ?? null) : null;
        if (!in_array($part, PageTransfers::PARTS, true)) return self::json(PageTransfers::invalid(['part' => 'The part is values, fields or sequences.']));
        if (!is_array($items) || !array_is_list($items) || count($items) > PageTransfers::MAX_ITEMS) {
            return self::json(PageTransfers::invalid(['items' => 'Send {"items": [...]} with at most ' . PageTransfers::MAX_ITEMS . ' items.']));
        }

        return self::json($this->transfers->import($metaPageId, $part, $items, $this->transfer($request)));
    }

    public function hold(Request $request, string $metaPageId): JsonResponse
    {
        $raw = $this->raw;
        $page = $this->transfers->page($metaPageId);
        if ($page === null) return self::json(PageTransfers::error(404, 'unknown_page', 'This page is not on this site.'));
        $data = json_decode($raw, true);
        $hold = is_array($data) ? ($data['hold'] ?? null) : null;
        $transfer = $this->transfer($request);
        $errors = array_filter([
            'hold' => !is_bool($hold) ? 'Send {"hold": true} or {"hold": false}.' : null,
            // Ang hold ay sa isang paglipat lang (ang hold:false ay sa parehong paglipat), kaya kailangan ang id nito.
            'X-Gateway-Transfer' => $transfer === '?' ? 'The transfer id is required.' : null,
        ]);
        if ($errors) return self::json(PageTransfers::invalid($errors));

        return self::json($this->transfers->hold($page, (int) $metaPageId, $hold, $transfer));
    }

    public function release(Request $request, string $metaPageId): JsonResponse
    {
        $raw = $this->raw;
        $page = $this->transfers->page($metaPageId);
        if ($page === null) return self::json(PageTransfers::error(404, 'unknown_page', 'This page is not on this site.'));
        $data = json_decode($raw, true);
        $to = is_array($data) ? ($data['to'] ?? null) : null;
        if (!ForbeastSite::known($to)) return self::json(PageTransfers::invalid(['to' => 'The site is ' . implode(' or ', array_keys(ForbeastSite::sites())) . '.']));

        return self::json($this->transfers->release($page, $metaPageId, $to));
    }

    public function activate(Request $request, string $metaPageId): JsonResponse
    {
        return self::json($this->transfers->activate((int) $metaPageId, $this->transfer($request)));
    }

    /** Ang sagot kapag hindi tatanggapin ang request (hindi naka-link, malaki, maling page id o pirma), o null. */
    private function refused(Request $request, string $metaPageId, ?string &$raw): ?JsonResponse
    {
        $this->company = null;
        // Spec 378: two or more companies: the secrets of the company whose address is the request host, else of every
        // active company. One company: [null] = today's secrets, read as the current company.
        $several = Company::several();
        $cos = $several ? (($host = Company::ofRequestHost($request)) !== null ? [$host] : Company::active()) : [null];
        $bySecret = [];
        foreach ($cos as $co) $bySecret[(string) $co] = $co === null ? self::secrets() : Company::as($co, fn () => self::secrets());
        // Ang site secret ng bawat naka-link na gateway (forbeast muna): ang tumugma ang tumawag.
        $secrets = $bySecret[''] ?? [];
        if (array_filter($bySecret) === []) return self::json(PageTransfers::error(503, 'not_linked', 'This site is not linked to Forbeast.'));
        if ((int) $request->server('CONTENT_LENGTH') > self::MAX_BODY || strlen($raw = (string) $request->getContent()) > self::MAX_BODY) {
            return self::json(PageTransfers::error(413, 'too_large', 'The request body is too large.'));
        }
        $ts = (string) $request->header('X-Gateway-Timestamp');
        $given = strtolower((string) $request->header('X-Gateway-Signature'));
        if (str_starts_with($given, 'sha256=')) $given = substr($given, 7);
        $body = $request->isMethod('GET') ? '' : $raw;
        $by = null;
        if ($given !== '' && preg_match('/^\d{1,12}$/', $ts) && abs(time() - (int) $ts) <= self::MAX_SKEW) {
            if (!$several) {
                foreach ($secrets as $g => $secret) {
                    if (hash_equals(hash_hmac('sha256', $ts . '.' . $body, $secret), $given)) { $by = $g; break; }
                }
            } else {
                // Spec 378: every secret is compared (no early exit); exactly one company must match.
                $hits = [];
                foreach ($bySecret as $co => $list) {
                    foreach ($list as $g => $secret) {
                        if (hash_equals(hash_hmac('sha256', $ts . '.' . $body, $secret), $given)) $hits[$co] ??= $g;
                    }
                }
                if (count($hits) === 1) {
                    $this->company = (string) array_key_first($hits);
                    $by = $hits[$this->company];
                }
            }
        }
        if ($by === null) return self::json(PageTransfers::error(401, 'bad_signature', 'The signature does not match.'));
        $this->gateway = $by;
        if (!preg_match('/^\d{1,20}$/', $metaPageId)) return self::json(PageTransfers::error(404, 'unknown_page', 'This page is not on this site.'));
        // Spec 378: one company's secret never reaches another company's page (nor a page of no company, D9).
        if ($this->company !== null) {
            $page = BotcakeChat::pageMap()[$metaPageId] ?? null;
            if ($page !== null && Company::ofPage($page) !== $this->company) {
                $this->company = null;

                return self::json(PageTransfers::error(404, 'unknown_page', 'This page is not on this site.'));
            }
        }

        return null;
    }

    /** @return array<string, string> gateway => site secret of each linked gateway of the current company (forbeast first) */
    private static function secrets(): array
    {
        return array_filter(array_combine(Gateways::ALL, array_map(fn ($g) => ForbeastSite::secret($g), Gateways::ALL)), fn ($s) => $s !== '');
    }

    /** Ang id ng paglipat (X-Gateway-Transfer), para sa history; "?" kapag wala o kakaiba. */
    private function transfer(Request $request): string
    {
        $id = trim((string) $request->header('X-Gateway-Transfer'));

        return preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) ? $id : '?';
    }

    /** @param array{http: int, body: array} $res */
    private static function json(array $res): JsonResponse
    {
        return response()->json($res['body'], $res['http']);
    }
}
