<?php

namespace App\Support;

use App\Models\Appointment;
use App\Services\ChatbotFields;
use App\Services\PageSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Spec 424: the type of a page, Orders or Appointments: one page setting (`chatbot.page_type`). A page without it takes its
 * company's business type (BusinessType), so every page of an Orders company is Orders and a new page of an Appointments
 * company is Appointments. The type decides the page's fields (ChatbotFields::usedFor), what Generate writes and whether
 * the page takes bookings (the booking screens and APIs list and accept Appointments pages only).
 */
final class PageType
{
    public const KEY = 'page_type';
    public const TYPES = BusinessType::TYPES;

    /** The type of $page (any spelling of its name). */
    public static function of(string $page, ?string $co = null): string
    {
        return self::ofPages([$page], $co)[$page];
    }

    /**
     * The type of each page, with one read per company of the pages asked (one for a list of one company's pages).
     * Spec 438: each page is read in its own company (companyOf), whatever company the work runs as (a command, a job or a
     * webhook runs as the server's company): its row there, else that company's business type.
     * @param list<string> $pages @return array<string, string> page => type, in the order asked
     */
    public static function ofPages(array $pages, ?string $co = null): array
    {
        $settings = app(PageSettings::class);
        $byCompany = [];
        foreach ($pages as $page) $byCompany[self::companyOf($page, $co)][] = $page;
        $types = [];
        foreach ($byCompany as $pc => $list) {
            $stored = self::stored($settings, (string) $pc);
            $companyType = null;
            foreach ($list as $page) {
                $v = $stored[$settings->pageKey($page)] ?? null;
                $types[$page] = isset(self::TYPES[$v ?? '']) ? $v : ($companyType ??= BusinessType::of((string) $pc));
            }
        }
        $out = [];
        foreach ($pages as $page) $out[$page] = $types[$page];

        return $out;
    }

    /**
     * Spec 438: the company a page's type is read in: the page's own company (its company row, Company::tagOf), not the
     * company the work runs as. A page with no company row keeps the rule before: $co (the caller's company), else
     * Company::ofPage (the server's company while it is the only active one), else the current company.
     */
    public static function companyOf(string $page, ?string $co = null): string
    {
        return Company::tagOf($page) ?? $co ?? Company::ofPage($page) ?? Company::current();
    }

    /** @return array<string, string> page key => stored type of company $co's pages (Company::scope: its rows only) */
    private static function stored(PageSettings $settings, string $co): array
    {
        $stored = [];
        try {
            $q = DB::table('page_settings')->where('provider', ChatbotFields::PROVIDER)->where('key', self::KEY)->where('active', true);
            foreach (Company::scope($q, 'page_name', $co)->orderBy('id')->get(['page_name', 'value']) as $r) {
                $stored[$settings->pageKey((string) $r->page_name)] = mb_strtolower(trim((string) $r->value));
            }
        } catch (Throwable) {
            // no settings table (a bare test database): every page takes its company's type
        }

        return $stored;
    }

    public static function appointments(string $page, ?string $co = null): bool
    {
        return self::of($page, $co) === BusinessType::APPOINTMENTS;
    }

    /** @return ?string the problem, or null when saved */
    public static function set(string $page, mixed $type, ?int $userId): ?string
    {
        $type = is_string($type) ? mb_strtolower(trim($type)) : '';
        if (!isset(self::TYPES[$type])) return 'Type: ' . implode(' or ', self::TYPES) . '.';
        app(PageSettings::class)->set($page, ChatbotFields::PROVIDER, self::KEY, $type, false, $userId);
        PageSettings::forget($page);
        BusinessType::syncNav();

        return null;
    }

    /**
     * The company takes bookings: an Appointments company, or one with at least one Appointments page. Amendment 424-1:
     * or one with bookings already (a page switched back to Orders keeps its bookings to see, change and cancel). The
     * reminders do not ask this (amendment 424-2: Reminders follows the bookings themselves).
     */
    public static function companyHasAppointments(?string $co = null): bool
    {
        $co ??= Company::current();
        if (BusinessType::appointments($co)) return true;
        if (self::companyHasBookings($co)) return true;
        try {
            $q = DB::table('page_settings')->where('provider', ChatbotFields::PROVIDER)->where('key', self::KEY)->where('active', true)->where('value', BusinessType::APPOINTMENTS);

            return Company::scope($q, 'page_name', $co)->exists();
        } catch (Throwable) {
            return false;
        }
    }

    /** Amendment 424-1: the company has bookings (any status, any page). */
    public static function companyHasBookings(string $co): bool
    {
        try {
            if (!Schema::hasTable('appointments')) return false;
            $q = Appointment::query();
            Company::scopeHost($q, 'host_scope', $co);

            return $q->exists();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Some page of the server is an Appointments page, or has bookings (amendment 424-1): the server's switch for the
     * Bookings link.
     */
    public static function anyAppointmentsPage(): bool
    {
        try {
            return DB::table('page_settings')->where('provider', ChatbotFields::PROVIDER)->where('key', self::KEY)->where('active', true)->where('value', BusinessType::APPOINTMENTS)->exists()
                || Schema::hasTable('appointments') && Appointment::query()->exists();
        } catch (Throwable) {
            return false;
        }
    }
}