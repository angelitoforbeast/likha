<?php

namespace App\Http\Controllers;

use App\Models\BotcakeChat;
use App\Services\Chatbot\MissedReplies;
use App\Services\Chatbot\MissedRepliesRefused;
use App\Services\Chatbot\MissedRepliesTooSlow;
use App\Services\Chatbot\ResponseSpeed;
use App\Support\NavAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Spec 325, /chatbot/speed/missed: the customers an outage left unanswered, previewed and answered again. Same access as
 * /chatbot/speed. The web request only previews (with a time budget) and starts the queued job; the runs are in the job.
 */
class ChatbotMissedRepliesController extends Controller
{
    public const TOO_SLOW = 'The preview is taking too long. Try a shorter window or fewer pages.';

    public function __construct(private MissedReplies $missed)
    {
    }

    public function index(Request $request)
    {
        $this->authorizeSpeed();
        $pages = array_flip(BotcakeChat::pageMap());
        ksort($pages, SORT_NATURAL | SORT_FLAG_CASE);
        $q = $request->query();
        $form = ['from' => (string) ($q['from'] ?? now()->subHours(6)->format('Y-m-d\TH:i')), 'to' => (string) ($q['to'] ?? now()->format('Y-m-d\TH:i')),
            'pages' => array_map('strval', (array) ($q['pages'] ?? []))];
        [$preview, $error] = [null, null];
        if (array_key_exists('from', $q) || array_key_exists('to', $q) || array_key_exists('pages', $q)) {
            try {
                $preview = $this->preview(MissedReplies::window($q));
            } catch (MissedRepliesRefused $e) {
                $error = $e->getMessage();
            } catch (MissedRepliesTooSlow) {
                $error = self::TOO_SLOW;
            }
        }

        return view('chatbot.speed-missed', ['pages' => $pages, 'form' => $form, 'preview' => $preview, 'error' => $error,
            'notice' => session('missed_notice'), 'current' => MissedReplies::current(), 'jobs' => MissedReplies::jobs()]);
    }

    /** The preview as JSON (the counts, not the customers), or 422 with the message. */
    public function previewJson(Request $request)
    {
        $this->authorizeSpeed();
        try {
            $p = $this->preview(MissedReplies::window($request->query()));
        } catch (MissedRepliesRefused $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (MissedRepliesTooSlow) {
            return response()->json(['message' => self::TOO_SLOW, 'slow' => true], 503);
        }
        unset($p['customers']);

        return response()->json($p);
    }

    /** Starts the send for the form's window: the job, or the reason it was refused. */
    public function send(Request $request)
    {
        $this->authorizeSpeed();
        try {
            $w = MissedReplies::window($request->all());
        } catch (MissedRepliesRefused $e) {
            return $this->answer($request, $e->getMessage(), 422);
        }
        try {
            $job = ResponseSpeed::withBudget(MissedReplies::PREVIEW_SECONDS, fn () => $this->missed->start($w, Auth::user()));
        } catch (MissedRepliesRefused $e) {
            return $this->answer($request, $e->getMessage(), 409);
        } catch (\Throwable $e) {
            if (!$e instanceof MissedRepliesTooSlow && !ResponseSpeed::isTimeout($e)) throw $e;
            $this->tooSlow($e);

            return $this->answer($request, self::TOO_SLOW, 503);
        }
        $msg = 'Sending to ' . number_format($job['total']) . ' customers, ' . MissedReplies::PER_MINUTE . ' a minute.';
        if ($request->expectsJson()) return response()->json(['message' => $msg, 'job' => self::shown($job)], 202);

        return redirect()->route('chatbot.speed.missed')->with('missed_notice', $msg);
    }

    /** Stops the running send (the job of the form, or the current one). */
    public function stop(Request $request)
    {
        $this->authorizeSpeed();
        $id = $request->input('job');
        $id = is_string($id) && preg_match('/^[0-9a-z-]{1,40}$/', $id) ? $id : (MissedReplies::current()['id'] ?? '');
        try {
            $job = $this->missed->stop((string) $id, Auth::user());
        } catch (MissedRepliesRefused $e) {
            return $this->answer($request, $e->getMessage(), 409);
        }
        if ($request->expectsJson()) return response()->json(['message' => $job['stop_reason'], 'job' => self::shown($job)]);

        return redirect()->route('chatbot.speed.missed')->with('missed_notice', $job['stop_reason']);
    }

    /** The current job (or ?job=<id>) for the screen's refresh: the numbers and the progress block's HTML. */
    public function progress(Request $request)
    {
        $this->authorizeSpeed();
        $id = $request->query('job');
        $job = is_string($id) && preg_match('/^[0-9a-z-]{1,40}$/', $id) ? MissedReplies::job($id) : MissedReplies::current();
        if ($job === null) return response()->json(['job' => null]);

        return response()->json(['job' => self::shown($job), 'html' => view('chatbot.partials.speed-missed-progress', ['job' => $job])->render()]);
    }

    /** The job as the screen shows it (no internal fields). */
    public static function shown(array $job): array
    {
        return array_intersect_key($job, array_flip(['id', 'status', 'by', 'started_at', 'finished_at', 'from', 'to', 'pages', 'total', 'pos', 'sent',
            'failed', 'skipped', 'sending', 'skipped_reasons', 'failed_reasons', 'stop_reason'])) + ['left' => max(0, (int) $job['total'] - (int) $job['pos'])];
    }

    private function preview(array $w): array
    {
        try {
            return ResponseSpeed::withBudget(MissedReplies::PREVIEW_SECONDS, fn () => $this->missed->preview($w));
        } catch (\Throwable $e) {
            if (!$e instanceof MissedRepliesTooSlow && !ResponseSpeed::isTimeout($e)) throw $e;
            $this->tooSlow($e);
            throw new MissedRepliesTooSlow($e->getMessage(), 0, $e);
        }
    }

    private function answer(Request $request, string $message, int $status)
    {
        if ($request->expectsJson()) return response()->json(['message' => $message], $status);

        return redirect()->route('chatbot.speed.missed', array_filter(['from' => $request->input('from'), 'to' => $request->input('to'), 'pages' => $request->input('pages')]))
            ->with('missed_notice', $message);
    }

    /** One log line per preview that went over its budget (no customer data). */
    private function tooSlow(\Throwable $e): void
    {
        Log::warning('Missed replies too slow', ['error' => mb_substr($e->getMessage(), 0, 200)]);
    }

    private function authorizeSpeed(): void
    {
        $raw = Auth::user()?->employeeProfile?->role ?? Auth::user()?->role ?? '';
        if (!NavAccess::allows(preg_replace('/\s+/u', ' ', trim((string) $raw)), '/chatblast')) abort(403);
    }
}
