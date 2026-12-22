<?php

namespace App\Http\Controllers\SiteIdentity;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SiteIdentityGuard;
use App\Support\AccountRoles;
use App\Support\BusinessType;
use App\Services\SiteIdentity\Actor;
use App\Services\SiteIdentity\IdentityError;
use App\Services\SiteIdentity\IdentityResponse;
use App\Support\Company;
use App\Support\CompanyLogo;
use App\Support\CompanyProfileForm;
use App\Support\CompanySettingsHub;
use App\Support\PlatformAdmins;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Spec 462 S6: the company settings page for the bot, the site's page minus every card (keys, Botcake, J&T, Meta app,
 * Image host, Astra stay on the site). Signed and guarded as every identity route; the actor is re-read on every call
 * (Actor::of) and must be an Owner or CEO of their company (403 forbidden for anyone else).
 * - GET company-settings: CompanySettingsHub::payload.
 * - POST company-settings/profile {industry, industry_other, profile, business_type?}: the page's rules
 *   (CompanyProfileForm); 200 with the fresh payload; 422 {error: invalid, message, errors: {field: [msg]}}; a business
 *   type change from anyone but a platform admin is 403 forbidden and nothing is saved.
 * Amendment 462-2: the profile POST also takes 
ame (trimmed, 2 to 80 characters).
 * - POST company-settings/logo {logo_base64}: PNG, JPEG or WebP up to 2 MB (CompanyLogo), replacing the old one; 200 with
 *   the fresh payload; 422 {error: invalid, message, errors: {logo: [msg]}}. A JSON body, as the sign-up's logo: the guard
 *   signs the body's exact bytes, which PHP does not keep for a multipart upload.
 * - DELETE company-settings/logo: no logo any more (the initials); 200 with the fresh payload.
 */
class CompanySettingsIdentityController extends Controller
{
    public function show(Request $request): Response
    {
        return $this->run($request, fn (Actor $a) => CompanySettingsHub::payload($a->id));
    }

    public function profile(Request $request): Response
    {
        return $this->run($request, function (Actor $a, array $body) {
            [$result, $errors] = CompanyProfileForm::submit($a->company, $body, PlatformAdmins::is($a->id));
            if ($result === CompanyProfileForm::FORBIDDEN) throw new IdentityError('forbidden', BusinessType::ONLY_PLATFORM);
            if ($result === CompanyProfileForm::INVALID) {
                throw new IdentityError('invalid', (string) reset($errors), ['errors' => array_map(fn ($m) => [(string) $m], $errors)]);
            }

            return CompanySettingsHub::payload($a->id);
        });
    }

    public function logo(Request $request): Response
    {
        return $this->run($request, function (Actor $a, array $body) {
            $path = CompanyLogo::fromBase64($body['logo_base64'] ?? null);
            if ($path === null) throw new IdentityError('invalid', CompanyLogo::REFUSED, ['errors' => ['logo' => [CompanyLogo::REFUSED]]]);
            CompanyLogo::replace($a->company, $path);

            return CompanySettingsHub::payload($a->id);
        });
    }

    public function removeLogo(Request $request): Response
    {
        return $this->run($request, function (Actor $a) {
            CompanyLogo::remove($a->company);

            return CompanySettingsHub::payload($a->id);
        });
    }

    private function run(Request $request, Closure $work): Response
    {
        try {
            $ctx = (array) $request->attributes->get('site_identity', []);
            $actor = Actor::of((int) ($ctx['actor'] ?? 0));
            if (!AccountRoles::isCeoOrOwner($actor->role)) throw new IdentityError('forbidden');
            $body = self::body((string) ($ctx['body'] ?? ''));

            return IdentityResponse::json(Company::as($actor->company, fn () => $work($actor, $body)));
        } catch (IdentityError $e) {
            return $e->render();
        } catch (Throwable $e) {
            SiteIdentityGuard::logException('site identity company settings call failed', $e, (string) $request->route()?->getName());

            return IdentityResponse::error('unavailable');
        }
    }

    private static function body(string $raw): array
    {
        if (trim($raw) === '') return [];
        try {
            $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw IdentityError::invalid('The body must be a JSON object.');
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) throw IdentityError::invalid('The body must be a JSON object.');

        return $data;
    }
}
