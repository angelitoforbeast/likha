<?php

namespace App\Services\Chat;

use App\Models\ChatConversation;
use App\Models\ChatMember;
use App\Models\User;
use App\Support\Company;
use App\Support\CompanyNoOwner;
use App\Support\UserCompanies;

/**
 * Likha Chat (spec 296): sino ang puwedeng gumawa ng ano. Lahat ng chat route ay dumadaan dito sa server.
 *  - basa: miyembro (pati ang umalis, hanggang sa pag-alis niya) o ang CEO (lahat ng conversation);
 *  - post: aktibong miyembro lang (ang CEO ay kailangang mag-join muna);
 *  - gumawa ng group: CEO o OIC; ayusin ang group (pangalan, miyembro): admin na miyembro o ang CEO.
 *
 * Spec 368f (Likha Chat per company): a conversation is the company of its creator (F1). A member always sees it; the
 * CEO's "all conversations" power covers the owner's every conversation, and another company's CEO only their own
 * company's (F2). With one company on the server nothing here reads a row or adds a clause.
 */
class ChatAccess
{
    public static function role(?User $user): string
    {
        return trim((string) $user?->employeeProfile?->role);
    }

    public static function isCeo(?User $user): bool
    {
        return self::role($user) === 'CEO';
    }

    public static function isOic(?User $user): bool
    {
        return str_contains(self::role($user), 'OIC');
    }

    public static function mayCreateGroup(User $user): bool
    {
        return self::isCeo($user) || self::isOic($user);
    }

    public static function membership(ChatConversation $c, User $user): ?ChatMember
    {
        return ChatMember::where('conversation_id', $c->id)->where('user_id', $user->id)->first();
    }

    /**
     * The conversation (404 when missing) and the viewer's membership. One the viewer may not read: 403 with one company
     * (as before), 404 with more (spec 368f item 3: another company's conversation does not exist for them).
     *
     * @return array{0: ChatConversation, 1: ?ChatMember}
     */
    public static function readable(int $id, User $user): array
    {
        $c = ChatConversation::findOrFail($id);
        $member = self::membership($c, $user);
        if (! self::mayRead($user, $member, $c)) {
            abort(Company::single() ? 403 : 404);
        }

        return [$c, $member];
    }

    public static function mayRead(User $user, ?ChatMember $member, ChatConversation $c): bool
    {
        return $member !== null || self::oversees($user, $c);
    }

    public static function mayPost(?ChatMember $member): bool
    {
        return $member !== null && $member->isActive();
    }

    public static function mayManage(ChatConversation $c, User $user, ?ChatMember $member): bool
    {
        return $c->isGroup() && (self::oversees($user, $c) || ($member?->isActive() && $member->role === ChatMember::ADMIN));
    }

    /** Hanggang saan ang nakikita: null = lahat; kung umalis na (at hindi CEO), hanggang sa oras ng pag-alis. */
    public static function visibleUntil(User $user, ?ChatMember $member, ChatConversation $c): ?\DateTimeInterface
    {
        if (self::oversees($user, $c) || $member === null || $member->isActive()) {
            return null;
        }

        return $member->left_at;
    }

    // ── spec 368f: the company of a conversation ────────────────────────────

    /**
     * F2: the CEO's "manage all chats" power over $c (read without being a member, join, manage, see edit history). One
     * company or the owner: every conversation; another company's CEO: their own company's only.
     */
    public static function oversees(User $user, ChatConversation $c): bool
    {
        if (! self::isCeo($user)) {
            return false;
        }

        return self::overseesAll($user) || self::companyOf($c) === Company::ofUser($user);
    }

    /** True when the server has one company or $user is the owner: no company limit on chats. Reads no chat row. */
    public static function overseesAll(User $user): bool
    {
        return Company::single() || CompanyNoOwner::isOwner($user);
    }

    /**
     * F1: the company of a conversation is its creator's. An AI conversation (spec 299, no creator) is its one person's;
     * a conversation with neither is the server's own company's. Review 2 of 368e (F1 applied): a conversation whose
     * members (present or past) are of more than one company is the owner's, the server's own company's: another company's
     * CEO then reads it only as a member. One company: no members read.
     */
    public static function companyOf(ChatConversation $c): string
    {
        $uid = (int) $c->created_by;
        if ($uid <= 0 && AiPost::isAiConversation($c)) {
            return Company::ofUser((int) (explode(':', (string) $c->direct_key)[2] ?? 0)); // one person: it cannot span
        }
        if (! Company::single() && self::spans($c)) {
            return Company::default();
        }

        return Company::ofUser($uid);
    }

    /** True when $c's members (any membership row, a past one too) are of more than one company. One indexed read. */
    public static function spans(ChatConversation $c): bool
    {
        $cos = [];
        foreach (ChatMember::where('conversation_id', $c->id)->pluck('user_id') as $uid) {
            $cos[Company::ofUser((int) $uid)] = true;
            if (count($cos) > 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Item 2: the "All conversations" list of a CEO who is not the owner keeps their own conversations (`me`, the viewer's
     * membership join) plus their company's (by creator; an AI conversation by its person). Review 2 (F1): not a
     * conversation with a member of another company (the owner's), unless the viewer is in it. One company or the owner:
     * no clause.
     */
    public static function scopeAll($query, User $viewer)
    {
        if (self::overseesAll($viewer)) {
            return $query;
        }
        $co = Company::ofUser($viewer);

        return $query->where(fn ($w) => $w->whereNotNull('me.id')
            ->orWhere(fn ($x) => UserCompanies::scope($x->whereNotNull('chat_conversations.created_by'), 'chat_conversations.created_by', $co)
                ->whereNotExists(fn ($e) => self::outside(
                    $e->from('chat_members as sp')->selectRaw('1')->whereColumn('sp.conversation_id', 'chat_conversations.id'), 'sp.user_id', $co,
                )))
            ->orWhere(fn ($x) => $x->whereNull('chat_conversations.created_by')
                ->where('chat_conversations.direct_key', 'like', AiPost::KEY_PREFIX . '%')
                ->whereExists(fn ($e) => UserCompanies::scope(
                    $e->from('chat_members as ai')->selectRaw('1')->whereColumn('ai.conversation_id', 'chat_conversations.id'),
                    'ai.user_id', $co,
                ))));
    }

    /** Keeps the rows of $query whose $column (a user id) is a user of another company than $co. */
    private static function outside($query, string $column, string $co)
    {
        if (Company::isDefault($co)) {
            $foreign = UserCompanies::foreignIds($co);

            return $foreign === [] ? $query->whereRaw('1 = 0') : $query->whereIn($column, $foreign);
        }

        return $query->whereNotIn($column, UserCompanies::idsOf($co));
    }

    /**
     * Item 4: people added to $c are of its company (F1), except when the owner adds them. One company: true, nothing
     * read.
     *
     * @param  int[]  $ids
     */
    public static function fitsCompany(ChatConversation $c, User $actor, array $ids): bool
    {
        if (self::overseesAll($actor)) {
            return true;
        }
        $co = self::companyOf($c);
        foreach ($ids as $id) {
            if (Company::ofUser((int) $id) !== $co) {
                return false;
            }
        }

        return true;
    }
}
