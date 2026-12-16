<?php

namespace App\Services\SiteIdentity;

use App\Support\Company;
use App\Support\NavMenu;
use App\Support\NavSections;
use Illuminate\Support\Facades\DB;

/**
 * Spec 392: the site's sidebar for one person, for the bot (GET menu). Built by the sidebar's own code, not a copy:
 * NavMenu::links() for the person's role and id (the layout's call, without "view as") grouped by NavSections::group(),
 * run as the person's company. The sections, labels, icons and order are the ones the sidebar draws for that person.
 *
 * Left out: the person's pins (a shortcut group that repeats links), and a link whose route_url is not a path on this
 * site (an absolute URL), since only a path can be opened through the sign-on. `active` is the link's is_active: only
 * active links are in the sidebar.
 */
final class SiteMenu
{
    /** @return array{company: string, sections: list<array{name: string, icon: string, items: list<array>}>} */
    public static function of(Actor $actor): array
    {
        // The role as the layout reads it: the profile's role as stored (NavLink::visibleFor maps the Owner).
        $role = DB::table('employee_profiles')->where('user_id', $actor->id)->value('role');

        $sections = Company::as($actor->company, function () use ($role, $actor) {
            $out = [];
            foreach (NavSections::group(NavMenu::links(is_string($role) ? $role : null, $actor->id)) as $section) {
                $items = [];
                foreach ($section['links'] as $link) {
                    $path = self::path($link->route_url ?? null);
                    if ($path === null) continue;
                    $items[] = [
                        'key' => (string) $link->key,
                        'label' => (string) $link->label,
                        'icon' => (string) ($link->icon ?: 'fa-solid fa-link'),
                        'path' => $path,
                        'active' => (bool) ($link->is_active ?? true),
                    ];
                }
                if ($items !== []) $out[] = ['name' => $section['name'], 'icon' => $section['icon'], 'items' => $items];
            }

            return $out;
        });

        return ['company' => $actor->company, 'sections' => $sections];
    }

    /** The link's url as the sidebar's href, when it is a path on this site; null for anything else. */
    private static function path(mixed $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '' || str_starts_with($url, '//') || preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) return null;
        $path = '/' . ltrim($url, '/');

        return BotSignOn::safePath($path) === $path ? $path : null;
    }
}
