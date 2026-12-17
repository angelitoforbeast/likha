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
     * The type of each page, with one read. @param list<string> $pages @return array<string, string> page => type
     */
    public static function ofPages(array $pages, ?string $co = null): array
    {
        $settings = app(PageSettings::class);
        $stored = [];
        try {
            $q = DB::table('page_settings')->where('provider', ChatbotFields::PROVIDER)->where('key', self::KEY)->where('active', true);
            foreach (Company::scope($q, 'page_name', $co)->orderBy('id')->get(['page_name', 'value']) as $r) {
                $stored[$settings->pageKey((string) $r->page_name)] = mb_strtolower(trim((string) $r->value));
            }
        } catch (Throwable) {
            // no settings table (a bare test database): every page takes its company's type
        }
        $out = [];
        $companyType = [];
        foreach ($pages as $page) {
            $v = $stored[$settings->pageKey($page)] ?? null;
            if (!isset(self::TYPES[$v ?? ''])) {
                $pc = $co ?? Company::ofPage($page) ?? Company::current();
                $v = $companyType[$pc] ??= BusinessType::of($pc);
            }
            $out[$page] = $v;
        }

        return $out;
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