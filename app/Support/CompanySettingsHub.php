<?php

namespace App\Support;

use App\Http\Controllers\BotcakeAccountController;
use App\Models\AllowedIp;
use App\Models\FeeSetting;
use App\Models\JntAccount;
use App\Models\PageSetting;
use App\Models\User;
use App\Services\BotcakeAccounts;
use App\Services\Chatbot\ChatbotAiKeys;
use App\Services\CompanySignup\SignupRequests;
use App\Services\Meta\MetaApp;
use App\Services\Meta\MetaPages;
use App\Services\PageSettings;
use App\Services\SiteIdentity\IdentitySwitch;
use App\Services\SiteIdentity\People;
use App\Support\OrgChart\OrgChartStore;
use App\Support\OrgChart\RoleAssigner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * Spec 462: the company's settings in one place, /company/settings (Owner and CEO). The page links to the screens that
 * hold the values; each card is shown only when the signed-in person may open its screen (that screen's own check), and
 * carries a status line that is a count or set / not set, never a value: no key, secret, token or last-4 of anything.
 * Every count is of the person's own company (Company::as), one cheap query each; a count that can't be read is left
 * out (the card still shows).
 *
 * payload() is the same page for the bot's identity API, minus every card: the company, its profile and the people count.
 */
final class CompanySettingsHub
{
    public const SECTIONS = ['People', 'Connections and keys', 'J&T and money', 'Access', 'Platform'];
    public const FEE_KEYS = ['cod_fee_rate', 'cod_fee_vat_rate', 'shipping_fee_per_order'];
    public const LOGO_MINUTES = 60;

    /**
     * The sections of the page for $user, in order, only those with a card.
     *
     * @return list<array{title: string, cards: list<array{key: string, href: string, icon: string, title: string, desc: string, status: ?string, tone: ?string}>}>
     */
    public static function sections(User $user, Request $request): array
    {
        $co = Company::ofUser($user);

        return Company::as($co, function () use ($user, $request, $co) {
            $role = $user->employeeProfile?->role;
            $top = AccountRoles::isCeoOrOwner($role);
            $admin = PlatformAdmins::is($user);
            $cards = [
                'People' => [
                    self::card(AccountRoles::managesUsersList($role), 'users', '/owner/users', 'fa-solid fa-users', 'Users',
                        'Everyone in the company: change details, turn accounts on or off.', fn () => self::count(self::people($co), 'person', 'people')),
                    self::card(AccountRoles::mayCreateAccounts($role), 'new_account', '/accounts/create', 'fa-solid fa-user-plus', 'New account',
                        'Make an account for a new staff member.', fn () => count(AccountRoles::creatableBy($role)) . ' roles you can give'),
                    self::card(self::safe(fn () => RoleAssigner::of((int) $user->id, $role, $co)->mayOpen()), 'roles', '/assign-roles', 'fa-solid fa-user-gear', 'Roles',
                        'Give each person the role they work in.', fn () => self::count(self::rolesInUse($co), 'role in use', 'roles in use')),
                    self::card(self::safe(fn () => IdentitySwitch::enabled()) && !People::inactive($user->employeeProfile?->status) && AccountRoles::managesChart($role),
                        'org_chart', '/org-chart', 'fa-solid fa-sitemap', 'Org chart', 'Teams, who reports to whom, and their pages.', fn () => self::chartBoxes($co)),
                ],
                'Connections and keys' => [
                    self::card($top, 'ai_keys', '/chatbot/ai-keys', 'fa-solid fa-key', 'AI keys', 'The AI keys the chatbot answers with.', fn () => self::aiKeys()),
                    self::card($top || $admin, 'meta_pages', '/meta/pages', 'fa-brands fa-facebook', 'Meta pages', 'Facebook pages connected through the Meta app.',
                        fn () => self::metaPages()),
                    self::card(self::safe(fn () => BotcakeAccountController::allowed($role)), 'botcake', '/chatbot/botcake-accounts', 'fa-solid fa-robot', 'Botcake accounts',
                        'The Botcake logins that bring in your pages.', fn () => self::count(self::botcakeAccounts(), 'account', 'accounts', 'No account yet')),
                ],
                'J&T and money' => [
                    self::card(true, 'jnt_accounts', '/jnt/accounts', 'fa-solid fa-building', 'J&T accounts', 'The J&T API accounts, one per shop.',
                        fn () => self::count(JntAccount::count(), 'account', 'accounts', 'No account yet')),
                    self::card(true, 'jnt_fees', '/jnt/fee-settings', 'fa-solid fa-coins', 'J&T fees', 'Shipping fee, COD and VAT rates for the profit numbers.',
                        fn () => self::feesToday($co)),
                    self::card($top, 'jnt_setup', '/jnt/config', 'fa-solid fa-sliders', 'J&T setup', 'Sender names, item types, page mapping and waybills.', null),
                ],
                'Access' => [
                    self::card(true, 'allowed_ips', '/allowed-ips', 'fa-solid fa-network-wired', 'Allowed IPs', 'The addresses staff may sign in from.',
                        fn () => self::count(self::allowedIps($co), 'address', 'addresses', 'No address yet')),
                    self::card($top && self::safe(fn () => Company::single() || CompanyNoOwner::isOwner($user)), 'menu_access', '/owner/nav-settings',
                        'fa-solid fa-bars-staggered', 'Menu access', 'Which roles see which menu links and pages.', null),
                    self::card($top, 'column_settings', '/owner/column-settings', 'fa-solid fa-table-columns', 'Column settings', 'Which columns each role sees in the reports.', null),
                    self::card($top, 'integrations', '/owner/integrations', 'fa-solid fa-plug', 'Integrations', 'Your Facebook pages and how each one is connected.', null),
                ],
                'Platform' => [
                    self::card($platform = $admin && PlatformHost::is($request), 'platform_companies', '/platform/companies', 'fa-solid fa-city', 'Companies',
                        'Approve sign-ups and look after every company.', fn () => self::pendingSignups() . ' waiting for approval'),
                    self::card($platform, 'platform_default_flow', '/platform/page-defaults', 'fa-solid fa-diagram-project', 'Default flow',
                        'The flow each business type starts with.', null),
                    self::card($platform, 'platform_meta_app', '/platform/meta-app', 'fa-solid fa-gears', 'Meta app', "This server's Meta app.",
                        fn () => MetaApp::on() ? 'Set' : 'Not set'),
                ],
            ];
            $out = [];
            foreach (self::SECTIONS as $title) {
                $shown = array_values(array_filter($cards[$title]));
                if ($shown !== []) $out[] = ['title' => $title, 'cards' => array_map(fn (array $c) => self::withStatus($c), $shown)];
            }

            return $out;
        });
    }

    /**
     * Spec 462 S6: the identity API's answer for $userId (an Owner or CEO, checked by the caller). Never a card, key or
     * status of the connections.
     */
    public static function payload(int $userId): array
    {
        $co = Company::ofUser($userId);
        $admin = PlatformAdmins::is($userId);

        return Company::as($co, fn () => [
            'company' => ['name' => Company::name($co), 'slug' => $co, 'logo_url' => self::logoUrl($co)],
            'profile' => ['industry' => CompanyProfile::industry($co), 'industry_other' => CompanyProfile::industryOther($co),
                'profile' => CompanyProfile::profile($co), 'business_type' => CompanyProfile::businessType($co)],
            'options' => ['industries' => CompanyProfile::INDUSTRIES, 'types' => CompanyProfile::TYPES,
                'appointment_industries' => CompanyProfile::APPOINTMENT_INDUSTRIES],
            'can_change_type' => $admin,
            'people' => ['count' => self::people($co) ?? 0],
            'platform' => ['is_admin' => $admin, 'pending_signups' => $admin ? self::pendingSignups() : null],
        ]);
    }

    /** A signed link to the company's stored logo (the page and the bot show it), or null when it has none. */
    public static function logoUrl(string $co): ?string
    {
        $path = CompanyProfile::logo($co);
        if ($path === null || !self::safe(fn () => Storage::disk('local')->exists($path))) return null;

        return URL::temporarySignedRoute('company.logo', now()->addMinutes(self::LOGO_MINUTES), ['company' => $co]);
    }

    /** Up to two initials of the company name, for a company with no logo. */
    public static function initials(string $name): string
    {
        $words = array_values(array_filter(preg_split('/\s+/u', trim($name)) ?: []));
        if (count($words) === 1) return mb_strtoupper(mb_substr($words[0], 0, 2));

        return mb_strtoupper(implode('', array_map(fn ($w) => mb_substr($w, 0, 1), array_slice($words, 0, 2))));
    }

    // ---- The status counts (each one query, the current company's rows) ----

    /** The active people of $co. */
    public static function people(string $co): ?int
    {
        return self::read(fn () => UserCompanies::scope(DB::table('users'), 'users.id', $co)
            ->whereNotExists(fn ($q) => $q->from('employee_profiles as ep')->whereColumn('ep.user_id', 'users.id')->whereRaw("LOWER(TRIM(ep.status)) = 'inactive'"))
            ->count());
    }

    private static function rolesInUse(string $co): ?int
    {
        return self::read(fn () => UserCompanies::scope(DB::table('users')->join('employee_profiles as ep', 'ep.user_id', '=', 'users.id'), 'users.id', $co)
            ->whereNotNull('ep.role')->where('ep.role', '<>', '')
            ->where(fn ($w) => $w->whereNull('ep.status')->orWhereRaw("LOWER(TRIM(ep.status)) <> 'inactive'"))
            ->distinct()->count('ep.role'));
    }

    private static function chartBoxes(string $co): ?string
    {
        $n = self::read(function () use ($co) {
            [$chart] = OrgChartStore::read($co);

            return $chart === null ? 0 : count($chart->boxes());
        });

        return $n === null ? null : ($n === 0 ? 'No chart yet' : self::count($n, 'box', 'boxes'));
    }

    /** "2 keys, 1 on" from the keys' info rows (never the secret rows). */
    private static function aiKeys(): ?string
    {
        $infos = self::read(fn () => app(PageSettings::class)->pageQuery(Company::allPage())->where('provider', ChatbotAiKeys::PROVIDER)
            ->where('key', 'like', 'k%.info')->where('active', true)->orderBy('id')->pluck('value', 'key')->all());
        if ($infos === null) return null;
        [$all, $on] = [0, 0];
        foreach ($infos as $key => $v) {
            $info = json_decode((string) $v, true);
            if (!preg_match('/^k[a-f0-9]{8}\.info$/', (string) $key) || !is_array($info) || !empty($info['deleted'])) continue;
            $all++;
            if ((bool) ($info['enabled'] ?? true)) $on++;
        }

        return $all === 0 ? 'No key yet' : self::count($all, 'key', 'keys') . ', ' . $on . ' on';
    }

    private static function metaPages(): ?string
    {
        if (!self::safe(fn () => MetaApp::on())) return 'Meta app not set up on this server';
        $n = self::read(fn () => Company::scope(PageSetting::where('provider', MetaPages::PROVIDER)->where('key', 'token')->where('active', true)
            ->whereNotNull('value')->where('value', '<>', ''), 'page_name')->distinct()->count('page_name'));

        return $n === null ? null : ($n === 0 ? 'No page connected yet' : self::count($n, 'page', 'pages') . ' connected');
    }

    private static function botcakeAccounts(): ?int
    {
        return self::read(fn () => app(PageSettings::class)->pageQuery(Company::allPage())->where('provider', BotcakeAccounts::PROVIDER)
            ->where('key', 'like', 'a%.info')->where('active', true)->distinct()->count('key'));
    }

    /** The three rates Overall Summary needs, each with a row in effect today (FeeSetting::getRate). */
    private static function feesToday(string $co): ?array
    {
        $set = self::read(function () use ($co) {
            $today = now()->toDateString();
            foreach (self::FEE_KEYS as $key) if (FeeSetting::getRate($key, $co, $today) === null) return false;

            return true;
        });
        if ($set === null) return null;

        return $set ? ['Set for today', null] : ["Not set for today: Overall Summary can't compute", 'warn'];
    }

    private static function allowedIps(string $co): ?int
    {
        return self::read(function () use ($co) {
            $q = AllowedIp::query();
            if (!Company::single()) $q->whereIn('host_key', AllowedIp::hostKeys($co));

            return $q->count();
        });
    }

    private static function pendingSignups(): int
    {
        return (int) self::read(fn () => count(array_filter(SignupRequests::all(), fn (array $r) => ($r['status'] ?? null) === SignupRequests::PENDING)));
    }

    // ---- Helpers ----

    private static function card(bool $show, string $key, string $href, string $icon, string $title, string $desc, ?\Closure $status): ?array
    {
        return $show ? compact('key', 'href', 'icon', 'title', 'desc', 'status') : null;
    }

    private static function withStatus(array $card): array
    {
        $s = $card['status'] === null ? null : self::read($card['status']);
        [$text, $tone] = is_array($s) ? $s : [$s, null];

        return ['status' => $text === null ? null : (string) $text, 'tone' => $tone] + $card;
    }

    private static function count(?int $n, string $one, string $many, ?string $none = null): ?string
    {
        if ($n === null) return null;
        if ($n === 0 && $none !== null) return $none;

        return $n . ' ' . ($n === 1 ? $one : $many);
    }

    /** $read's answer, or null when it fails (a table missing on this line): logged, the page still opens. */
    private static function read(\Closure $read): mixed
    {
        try {
            return $read();
        } catch (Throwable $e) {
            Log::warning('company settings: a status could not be read', ['exception' => $e::class]);

            return null;
        }
    }

    private static function safe(\Closure $check): bool
    {
        return (bool) self::read($check);
    }
}
