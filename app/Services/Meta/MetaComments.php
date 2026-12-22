<?php

namespace App\Services\Meta;

use App\Services\Chatbot\GatewayComments;
use Throwable;

/**
 * Spec 454 S-07: the answer to a comment on a meta page, straight to Meta (GatewayComments hands it here): a public reply
 * under the comment (POST /{comment}/comments) and the one private reply to its author (POST /{page}/messages with the
 * comment as recipient). The result has GatewayComments' shape, so CommentReplies handles it as a gateway's. Never tried
 * again here (Meta takes one private reply per comment): a timeout is unknown (it may be posted), Meta's "already
 * replied" is already_replied, a refusal for permission is no_permission (the page keeps its messages), and anything
 * else, a rate limit included, is failed with Meta's code. "Reconnect the page" goes to the probe (MetaPages::rejected).
 */
class MetaComments
{
    private const ALREADY_REPLIED = 10900;

    public function __construct(private GraphClient $graph, private MetaPages $pages)
    {
    }

    /** @return array{status: string, error: ?string, http: ?int, comment_id: ?string, code: ?string} */
    public function reply(string $pageName, string $pageId, string $commentId, string $message): array
    {
        return $this->call($pageName, fn (MetaApp $app, string $page, string $token) => ['comment_id' => $this->graph->replyToComment($app, $commentId, $token, $message)]);
    }

    /** @return array{status: string, error: ?string, http: ?int, comment_id: ?string, code: ?string} */
    public function privateReply(string $pageName, string $pageId, string $commentId, string $text): array
    {
        return $this->call($pageName, function (MetaApp $app, string $page, string $token) use ($pageId, $commentId, $text) {
            $this->graph->privateReply($app, $this->pages->pageId($page) ?: $pageId, $token, $commentId, $text);

            return ['comment_id' => null];
        });
    }

    private function call(string $pageName, \Closure $send): array
    {
        $app = MetaApp::current();
        $token = $this->pages->token($pageName);
        if (! $app->configured() || $token === '') {
            return ['status' => 'failed', 'error' => $app->configured() ? MetaProvider::NOT_CONNECTED : MetaProvider::NOT_SET_UP, 'http' => null, 'comment_id' => null, 'code' => 'not_set_up'];
        }
        if ($this->pages->needsReconnect($pageName)) {
            return ['status' => 'failed', 'error' => MetaProvider::said(SendFailure::RECONNECT_PAGE, null), 'http' => null, 'comment_id' => null, 'code' => 'reconnect_page'];
        }
        try {
            $r = $send($app, $pageName, $token);
            $this->pages->commented($pageName, true);

            return ['status' => 'sent', 'error' => null, 'http' => 200, 'comment_id' => $r['comment_id'], 'code' => null];
        } catch (GraphException $e) {
            return $this->failure($pageName, $token, $e);
        } catch (Throwable $e) {
            report($e);

            return ['status' => 'failed', 'error' => 'Meta refused it', 'http' => null, 'comment_id' => null, 'code' => 'error'];
        }
    }

    private function failure(string $pageName, string $token, GraphException $e): array
    {
        $reason = SendFailure::reason($e->metaCode, $e->metaSubcode);
        $status = match (true) {
            in_array($e->network, ['timeout', 'other'], true) => GatewayComments::UNKNOWN,
            $e->metaCode === self::ALREADY_REPLIED || $e->metaSubcode === self::ALREADY_REPLIED => GatewayComments::ALREADY_REPLIED,
            SendFailure::commentsRefused($e->metaCode, $e->metaSubcode) => GatewayComments::NO_PERMISSION,
            default => 'failed',
        };
        if ($reason === SendFailure::RECONNECT_PAGE) $this->pages->rejected($pageName, $token);
        $why = $status === GatewayComments::UNKNOWN ? 'Meta did not answer in time; it may have been posted' : MetaProvider::said($reason, $e);
        if ($status === GatewayComments::NO_PERMISSION) {
            $this->pages->commented($pageName, false);
            $why = GatewayComments::REFUSED_PREFIX.' '.$why;
        }

        return ['status' => $status, 'error' => mb_substr($why, 0, 255), 'http' => $e->httpStatus, 'comment_id' => null,
            'code' => $e->metaCode !== null ? 'meta_'.$e->metaCode : ($e->network !== null ? 'no_answer' : 'error')];
    }
}
