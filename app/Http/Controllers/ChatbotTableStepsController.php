<?php

namespace App\Http\Controllers;

use App\Services\Chatbot\ChatbotSheet;
use App\Services\Chatbot\TableSettings;
use App\Services\Chatbot\TableSources;
use App\Services\Chatbot\TableStep;
use App\Support\NavAccess;
use Google\Service\Exception as GoogleException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * /chatbot/table-steps (spec 355): the CEO's settings of the flow's table steps (Get row, Insert row, Update row, Upsert):
 * which of our tables and columns a step may read or write, the saved sources, and the trusted internal API hosts. CEO
 * only (403 for everyone else), the same check as /chatbot/webhooks, because a source can hold a company key and reads
 * and writes the business's data. A key is never shown: the last 4 characters only.
 * The editor's columns call (/chatbot/table-sources/{id}/columns) has the editor's access and gives column names only.
 */
class ChatbotTableStepsController extends Controller
{
    public function __construct(private TableSettings $settings, private TableSources $sources)
    {
    }

    public static function allowed(): bool
    {
        return ChatbotAiKeyController::allowed();
    }

    private function checkAccess(): void
    {
        if (!self::allowed()) abort(403);
    }

    private function id(string $id): string
    {
        return preg_match(TableSources::ID, $id) ? $id : abort(404);
    }

    public function index(Request $request)
    {
        $this->checkAccess();
        $allowed = $this->settings->tables();
        $listing = $this->settings->tableListing();
        $add = is_string($request->query('add')) && in_array($request->query('add'), $listing, true) && !isset($allowed[$request->query('add')]) ? $request->query('add') : null;
        $grid = fn (string $t) => ['name' => $t, 'columns' => $this->settings->columns($t), 'indexed' => $this->settings->leadingIndexColumns($t),
            'read' => $allowed[$t]['read'] ?? [], 'write' => $allowed[$t]['write'] ?? []];

        return view('chatbot.table-steps', [
            'tables' => array_map($grid, array_keys($allowed)),
            'adding' => $add !== null ? $grid($add) : null,
            'listing' => array_values(array_diff($listing, array_keys($allowed))),
            'usable' => array_keys(array_filter($allowed, fn ($t) => $t['read'] || $t['write'])),
            'sources' => array_values($this->sources->all()),
            'kinds' => TableSources::KINDS,
            'methods' => TableSources::METHODS,
            'hosts' => $this->settings->apiHosts(),
            'max' => TableSources::MAX,
            'never' => TableSettings::NEVER_WRITE,
        ]);
    }

    public function saveTable(Request $request)
    {
        $this->checkAccess();
        $table = $request->input('table');
        $error = $this->settings->saveTable($table, $request->input('read', []), $request->input('write', []), Auth::id());

        return $error ? redirect()->route('chatbot.table-steps')->withErrors(['table' => $error])
            : redirect()->route('chatbot.table-steps')->with('status', 'Table ' . $table . ' saved.');
    }

    public function saveHosts(Request $request)
    {
        $this->checkAccess();
        $error = $this->settings->saveHosts($request->input('hosts'), Auth::id());

        return $error ? redirect()->route('chatbot.table-steps')->withErrors(['hosts' => $error])->withInput()
            : redirect()->route('chatbot.table-steps')->with('status', 'Trusted hosts saved.');
    }

    public function store(Request $request)
    {
        $this->checkAccess();
        $r = $this->sources->add($this->form($request), $request->input('key'), Auth::id());

        return $this->back($request, $r, 'Source added.');
    }

    public function update(Request $request, string $id)
    {
        $this->checkAccess();
        $r = $this->sources->update($this->id($id), $this->form($request), $request->input('key'), $request->boolean('clear_key'), Auth::id());

        return $this->back($request, $r, 'Source saved.');
    }

    public function destroy(string $id)
    {
        $this->checkAccess();
        $error = $this->sources->delete($this->id($id), Auth::id());

        return redirect()->route('chatbot.table-steps')->with($error ? 'error' : 'status', $error ?? 'Source deleted. A flow step that still uses it goes to failed with "' . TableStep::MISSING . '".');
    }

    /** The source's column names for the step form: a sheet's row 1 (cached 5 minutes), our table's allowed columns, an API's fields. */
    public function columns(string $id, ChatbotSheet $sheet)
    {
        $raw = Auth::user()?->employeeProfile?->role ?? Auth::user()?->role ?? '';
        if (!NavAccess::allows(preg_replace('/\s+/u', ' ', trim((string) $raw)), '/chatblast')) abort(403);
        $s = $this->sources->find($this->id($id)) ?? abort(404);
        if ($s['kind'] !== 'sheet') return response()->json(['columns' => $this->sources->columns($s)]);
        try {
            $headers = array_values(array_filter($sheet->headers($s['sheet'], $s['tab']), fn ($h) => $h !== ''));
        } catch (GoogleException $e) {
            if (in_array($e->getCode(), [403, 404], true)) return response()->json(['error' => 'Share this sheet with ' . ChatbotSheet::SHARE_EMAIL . ' as Editor.'], 422);
            if (str_contains(mb_strtolower($e->getMessage()), 'unable to parse range')) return response()->json(['error' => 'The tab "' . $s['tab'] . '" was not found in the sheet.'], 422);
            report($e);

            return response()->json(['error' => 'Google did not answer. Try again in a minute.'], 502);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'Google did not answer. Try again in a minute.'], 502);
        }

        return response()->json(['columns' => ['read' => $headers, 'write' => $headers, 'lookup' => $headers]]);
    }

    /** The form's fields (never the key: it is passed on its own). */
    private function form(Request $request): array
    {
        return $request->only(['name', 'kind', 'sheet', 'tab', 'table', 'url', 'method', 'internal', 'auth_header', 'auth_bearer', 'body', 'rows_path', 'fields', 'lookup_only']);
    }

    /** The key is never put back in the form (nor in the session's old input). */
    private function back(Request $request, array $r, string $done)
    {
        if ($r['error'] !== null) {
            return redirect()->route('chatbot.table-steps')->withErrors([$r['field'] ?? 'name' => $r['error']])->withInput($request->except('key'));
        }

        return redirect()->route('chatbot.table-steps')->with('status', trim($done . ' ' . ($r['note'] ?? '')));
    }
}
