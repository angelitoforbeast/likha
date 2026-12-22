<?php

namespace App\Support;

use Illuminate\Support\Collection;

/**
 * Ang nav ng Chatblast app (To send, History, Messages, Sequences, Chats, Page settings) at ng Chatbot (ang switcher sa top
 * bar ang daan sa pagitan ng dalawa), at ang Chatblast at Chatbot links sa main nav ng Likha. Ang access ay galing sa /owner/nav-settings (NavAccess): /chatblast para sa unang anim, at ang link ng page
 * settings sa luma o bagong path nito.
 */
class ChatblastNav
{
    /** Ang route_url ng page settings sa nav-settings: ang luma (bago lumipat sa Chatblast) at ang bago. */
    public const PAGE_SETTINGS = ['/page-settings', '/chatblast/page-settings'];

    public static function allowsPageSettings(?string $role): bool
    {
        return NavAccess::allows($role, self::PAGE_SETTINGS);
    }

    /**
     * Ang mga item na mabubuksan ng role, may `active` ayon sa kasalukuyang request.
     *
     * @return array<int, array{label: string, url: string, active: bool}>
     */
    public static function items(?string $role): array
    {
        if (request()->is('chatbot', 'chatbot/*')) return self::chatbotItems($role);

        $items = [];
        if (NavAccess::allows($role, '/chatblast')) {
            $items[] = ['label' => 'To send', 'url' => '/chatblast', 'active' => request()->is('chatblast', 'chatblast/messages/*')];
            $items[] = ['label' => 'History', 'url' => '/chatblast/history', 'active' => request()->is('chatblast/history')];
            $items[] = ['label' => 'Messages', 'url' => '/chatblast/campaigns', 'active' => request()->is('chatblast/campaigns*')];
            $items[] = ['label' => 'Sequences', 'url' => '/chatblast/sequence', 'active' => request()->is('chatblast/sequence*')];
            $items[] = ['label' => 'Broadcast', 'url' => '/chatblast/broadcast', 'active' => request()->is('chatblast/broadcast*')];
            $items[] = ['label' => 'Chats', 'url' => '/chatblast/chats', 'active' => request()->is('chatblast/chats*')];
        }
        if (self::allowsPageSettings($role)) {
            $items[] = ['label' => 'Page settings', 'url' => '/chatblast/page-settings', 'active' => request()->is('chatblast/page-settings*')];
        }

        return $items;
    }

    /**
     * Ang nav ng /chatbot (Flow, Sequences, Page settings, Chats, Inbox, Replies, Results, Test). Access gaya ng /chatblast.
     * @return array<int, array{label: string, url: string, active: bool}>
     */
    public static function chatbotItems(?string $role): array
    {
        if (!NavAccess::allows($role, '/chatblast')) return [];

        $items = [
            ['label' => 'Flow', 'url' => '/chatbot', 'active' => request()->is('chatbot', 'chatbot/flows*')],
            ['label' => 'Sequences', 'url' => '/chatbot/sequences', 'active' => request()->is('chatbot/sequences*')],
            ['label' => 'Page settings', 'url' => '/chatbot/pages', 'active' => request()->is('chatbot/pages*')],
            ['label' => 'Chats', 'url' => '/chatbot/chats', 'active' => request()->is('chatbot/chats*')],
            ['label' => 'Inbox', 'url' => '/chatbot/inbox', 'active' => request()->is('chatbot/inbox*')],
            ['label' => 'Replies', 'url' => '/chatbot/replies', 'active' => request()->is('chatbot/replies*')],
            ['label' => 'Results', 'url' => '/chatbot/results', 'active' => request()->is('chatbot/results*')],
            ['label' => 'Health', 'url' => '/chatbot/health', 'active' => request()->is('chatbot/health*')],
            ['label' => 'Speed', 'url' => '/chatbot/speed', 'active' => request()->is('chatbot/speed*')],
            ['label' => 'Live', 'url' => '/chatbot/live', 'active' => request()->is('chatbot/live*')],
            ['label' => 'Test', 'url' => '/chatbot/test', 'active' => request()->is('chatbot/test*')],
        ];
        // Owners (kung aling site ang may-ari ng bawat page): CEO at marketing lang, gaya ng ChatbotOwnersController.
        if (\App\Http\Controllers\ChatbotOwnersController::opens($role)) {
            $items[] = ['label' => 'Owners', 'url' => '/chatbot/owners', 'active' => request()->is('chatbot/owners*')];
        }
        // Spec 454: the pages on the server's own Meta app, only when the server has one, for the Owner and CEOs.
        $user = \Illuminate\Support\Facades\Auth::user();
        if (\App\Services\Meta\MetaApp::on() && $user instanceof \App\Models\User && $user->isCeoOrOwner()) {
            $items[] = ['label' => 'Meta pages', 'url' => '/meta/pages', 'active' => request()->is('meta/pages*')];
        }

        return $items;
    }

    /**
     * Ang main nav ng Likha na iisa na ang Chatblast at Page Settings: kapag nakikita ang Chatblast link, tinatanggal
     * ang page settings; kapag page settings lang, ito ang nagiging "Chatblast" link papunta sa page settings (ang
     * /chatblast ay 404 sa role na iyon). Sa memory lang: walang isinusulat sa nav_links.
     */
    public static function mainLinks(Collection $links): Collection
    {
        $path = fn ($link) => '/' . ltrim((string) $link->route_url, '/');
        $isPageSettings = fn ($link) => in_array($path($link), self::PAGE_SETTINGS, true);
        $hasChatblast = $links->contains(fn ($link) => $path($link) === '/chatblast');

        // Spec 412 (amendment 412-1): Bookings only in an Appointments company (the request's company). Read only when the
        // link is in the list.
        // Spec 424: or an Orders company with at least one Appointments page.
        $bookingsOff = $links->contains(fn ($link) => $path($link) === '/bookings') && !PageType::companyHasAppointments(Company::current());

        $shown = false;
        return $links->filter(function ($link) use ($isPageSettings, $hasChatblast, $path, &$shown, $bookingsOff) {
            if ($bookingsOff && $path($link) === '/bookings') return false;
            // Ang Chatbot ay para lang sa may /chatblast (gaya ng mga route ng /chatbot).
            if ($path($link) === '/chatbot') return $hasChatblast;
            if (!$isPageSettings($link)) return true;
            if ($hasChatblast || $shown) return false;
            return $shown = true;
        })->map(function ($link) use ($isPageSettings) {
            if (!$isPageSettings($link)) return $link;
            $link = clone $link;
            $link->label = 'Chatblast';
            $link->route_url = '/chatblast/page-settings';
            $link->active_pattern = 'chatblast*';
            return $link;
        })->values();
    }
}
