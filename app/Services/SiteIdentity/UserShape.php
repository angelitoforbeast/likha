<?php

namespace App\Services\SiteIdentity;

use App\Support\AccountRoles;
use App\Support\Company;
use Carbon\Carbon;

/**
 * Spec 379: the only form in which the identity API gives a person: exactly these eight fields. Built from named
 * columns only (never a whole row or model), so no password, password copy or remember token can ever be in it.
 */
final class UserShape
{
    public const FIELDS = ['id', 'name', 'email', 'company', 'role', 'active', 'google_linked', 'updated_at'];

    /** $user: id, name, email, google_subject, updated_at; $profile: name, role, status, updated_at (or null). */
    public static function of(object $user, ?object $profile): array
    {
        $role = $profile?->role;
        $times = array_filter([$user->updated_at ?? null, $profile?->updated_at ?? null]);
        $updated = $times === [] ? null : max(array_map(fn ($t) => Carbon::parse($t)->getTimestamp(), $times));

        return [
            'id' => (int) $user->id,
            'name' => (string) (trim((string) ($profile?->name ?? '')) !== '' ? $profile->name : $user->name),
            'email' => (string) $user->email,
            'company' => Company::ofUser((int) $user->id),
            'role' => AccountRoles::canonical($role) ?? ($role === null || trim((string) $role) === '' ? null : trim((string) $role)),
            'active' => !People::inactive($profile?->status),
            'google_linked' => trim((string) ($user->google_subject ?? '')) !== '',
            'updated_at' => $updated === null ? null : Carbon::createFromTimestamp($updated)->setTimezone(config('app.timezone'))->toIso8601String(),
        ];
    }
}
