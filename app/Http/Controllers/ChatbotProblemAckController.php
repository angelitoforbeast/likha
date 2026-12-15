<?php

namespace App\Http\Controllers;

use App\Models\BotcakeChat;
use App\Services\Chatbot\ProblemAcks;
use App\Services\Chatbot\ProblemsPanel;
use App\Services\PageSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Ang Acknowledge, Done at Undo ng isang linya sa banner ng mga problema (ProblemsPanel), may note. Sinumang naka-login sa
 * Chatbot screens ay pwede; ang sino at kailan ay nasa row (page settings, may created_by).
 */
class ChatbotProblemAckController extends Controller
{
    /** Ang pinakamatagal na Acknowledge: 90 araw, gaya ng ProblemAcks. */
    private const MAX_MINUTES = 90 * 24 * 60;

    public function __construct(private PageSettings $settings, private ProblemAcks $acks)
    {
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'page' => ['required', 'string', 'max:255'],
            'kind' => ['required', 'string', 'size:12'],
            'status' => ['required', 'in:ack,done,clear'],
            'note' => ['nullable', 'string', 'max:' . ProblemAcks::MAX_NOTE],
            'until' => ['nullable', 'string', 'max:20'],
            'minutes' => ['nullable', 'integer', 'min:1', 'max:' . self::MAX_MINUTES],
            'level' => ['nullable', 'string', 'max:10'],
        ]);
        // Ang page ay dapat nasa listahan ng chatbot (hindi gumagawa ng bagong page sa settings).
        // Ang linya para sa buong site (ProblemsPanel::SITE) ay may sariling ack din.
        $known = $data['page'] === ProblemsPanel::SITE
            || (in_array($this->settings->pageKey($data['page']), array_map(fn ($p) => $this->settings->pageKey($p), BotcakeChat::pageMap()), true)
                // Spec 381 L15: only the viewer's company's page (its page rows; a shared channel's own row too).
                && \App\Support\Company::ownsPageRows($data['page']));
        if (!$known) return response()->json(['error' => 'This page is not on the chatbot list.'], 422);

        $res = $this->acks->set($data['page'], $data['kind'], $data['status'], (string) ($data['note'] ?? ''), $this->until($data),
            (string) ($data['level'] ?? 'white'), $request->user());
        if (!$res['ok']) return response()->json(['error' => $res['error']], 422);

        return response()->json(['ok' => true]);
    }

    /**
     * Acknowledge all o Done all: ang lahat ng linyang nakikita ngayon sa banner, iisang note (at tagal, sa Acknowledge).
     * CEO lang. Ang bawat linya ay sariling row, kaya bumabalik pa rin ang bawat isa ayon sa sarili nitong panuntunan.
     */
    public function storeAll(Request $request): JsonResponse
    {
        $role = preg_replace('/\s+/u', ' ', trim((string) ($request->user()?->employeeProfile?->role ?? $request->user()?->role ?? '')));
        if (!\App\Support\AccountRoles::isCeoOrOwner($role)) return response()->json(['error' => 'Only the CEO can acknowledge or mark all done.'], 403);
        $data = $request->validate([
            'status' => ['required', 'in:ack,done'],
            'note' => ['required', 'string', 'max:' . ProblemAcks::MAX_NOTE],
            'until' => ['nullable', 'string', 'max:20'],
            'minutes' => ['nullable', 'integer', 'min:1', 'max:' . self::MAX_MINUTES],
        ]);
        $until = $this->until($data);
        $panel = app(ProblemsPanel::class)->panel();
        $done = 0;
        foreach ($panel['pages'] ?? [] as $p) {
            foreach ($p['lines'] as $l) {
                if (empty($l['kind'])) continue;
                $res = $this->acks->set($p['page'], $l['kind'], $data['status'], $data['note'], $until, $l['level'], $request->user());
                if (!$res['ok']) return response()->json(['error' => $res['error'], 'saved' => $done], 422);
                $done++;
            }
        }

        return response()->json(['ok' => true, 'saved' => $done]);
    }

    /**
     * Hanggang kailan ang Acknowledge: "minutes" mula ngayon (1 minuto, 15 minuto, 1 oras, 1 araw...), binibilang ng server
     * kaya hindi naaapektuhan ng orasan ng browser; o "until": isang petsa, o petsa at oras ("Y-m-d H:i").
     */
    private function until(array $data): ?string
    {
        if (!empty($data['minutes'])) return now()->addMinutes((int) $data['minutes'])->format('Y-m-d H:i:s');

        return $data['until'] ?? null;
    }
}
