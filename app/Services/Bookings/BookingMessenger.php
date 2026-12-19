<?php

namespace App\Services\Bookings;

use App\Services\Chatbot\ChatbotProvider;
use App\Services\Chatbot\MessagingProvider;

/**
 * Spec 412: a booking message to the customer in Messenger, through the chatbot's own outbound path (ChatbotProvider: the
 * page's Botcake or its gateway), as an UPDATE (not a reply to a customer message). That path takes no message tag
 * (MessagingProvider::send has RESPONSE and UPDATE only), so Meta's CONFIRMED_EVENT_UPDATE tag is not sent: outside the
 * 24-hour window the send can fail, and the failure is recorded on the booking. Tests replace this class (no network).
 *
 * Spec 447: message() also takes quick replies ([{title, payload}]; the gateway's buttons route sends them, Botcake and
 * the other routes drop them and send the text only, BotcakeOutbox::wire) and the messaging type: RESPONSE for an answer
 * to the customer's own message (the reminder reply handler), UPDATE for the reminder.
 */
class BookingMessenger
{
    /** @return array{status: string, error: ?string} status: sent | failed | skipped */
    public function send(string $pageName, string $pageId, string $psid, string $text): array
    {
        return $this->message($pageName, $pageId, $psid, $text);
    }

    /** @param list<array{title: string, payload: string}> $quick @return array{status: string, error: ?string} */
    public function message(string $pageName, string $pageId, string $psid, string $text, array $quick = [], string $type = MessagingProvider::UPDATE): array
    {
        $m = ['type' => 'text', 'text' => $text] + ($quick !== [] ? ['quick_replies' => array_values($quick)] : []);
        $r = ChatbotProvider::for($pageName)->send($pageName, $pageId, $psid, [$m], ChatbotProvider::ref(), $type === MessagingProvider::RESPONSE ? MessagingProvider::RESPONSE : MessagingProvider::UPDATE);

        return ['status' => (string) ($r['status'] ?? 'failed'), 'error' => isset($r['error']) ? mb_substr((string) $r['error'], 0, 200) : null];
    }
}
