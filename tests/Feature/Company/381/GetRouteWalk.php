<?php

namespace Tests\Feature\Company\S381;

use App\Models\PageSetting;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * Spec 381 Guard 1's route walk, shared (spec 385 A.1 walks the same routes as a CEO and as an Owner): the GET routes of
 * the web group, the seeded rows of both companies, the id of the viewer's company's row for each route that needs one,
 * and the query string of the routes that need input. Moved here unchanged from EveryGetRouteTest.
 */
trait GetRouteWalk
{
    /** @var array<string, array<string, int|string>> company => name => id of its seeded row */
    private array $ids = [];

    /**
     * The query string of a route that needs input to read anything (else it answers 422 and reads nothing).
     */
    private const QUERY = [
        'jnt/supply' => 'start_date=2026-12-01&end_date=2026-12-01',
        'macro_output/download' => 'date=2026-12-01',
        'owner/private/data' => 'start_date=2026-12-01&end_date=2026-12-01',
        'owner/private/breakdown' => 'start_date=2026-12-01&end_date=2026-12-01',
        'owner/private/item-summary' => 'start_date=2026-12-01&end_date=2026-12-01',
        'owner/private/page-range-breakdown' => 'start_date=2026-12-01&end_date=2026-12-01',
        'summary/overall/data' => 'start_date=2026-12-01&end_date=2026-12-01',
        'jnt/remittance' => 'start_date=2026-11-30&end_date=2026-12-01',
        'encoder/checker_1/ai-checker/answers' => 'date=2026-12-01',
    ];

    /** The setUp of the walk: the index, the MySQL functions sqlite lacks, both companies and their rows. */
    protected function walkSetUp(): void
    {
        // Spec 381 L38: the routes as released: the usage page index of chatbot_ai_requests is built before the code.
        (require base_path('database/migrations/later/2026_12_15_381000_add_usage_page_index_to_chatbot_ai_requests.php'))->up();
        \Illuminate\Support\Facades\Cache::forget(\App\Services\Chatbot\ChatbotAiUsage::INDEX_CACHE);
        $this->mysqlFunctions();
        $pdo = DB::connection()->getPdo();
        $add = fn (string $name, callable $fn, int $args) => method_exists($pdo, 'createFunction')
            ? $pdo->createFunction($name, $fn, $args) : $pdo->sqliteCreateFunction($name, $fn, $args);
        $add('REGEXP_REPLACE', fn ($s, $p, $r) => $s === null ? null : preg_replace('/' . str_replace('/', '\/', (string) $p) . '/u', (string) $r, (string) $s), 3);
        $add('HOUR', fn ($d) => $d === null ? null : (int) date('G', strtotime((string) $d)), 1);
        $add('MINUTE', fn ($d) => $d === null ? null : (int) date('i', strtotime((string) $d)), 1);
        $add('JSON_UNQUOTE', fn ($s) => is_string($s) && strlen($s) > 1 && $s[0] === '"' ? json_decode($s) : $s, 1);
        $add('CHAR_LENGTH', fn ($s) => $s === null ? null : mb_strlen((string) $s), 1);
        $this->twoCompanies();
        $this->seedBoth();
    }

    /** A statement listed in route-allow-381.php 'statements' (global by design): its SQL and bindings match a pattern. */
    private function byDesign(string $sql, array $bindings, array $patterns): bool
    {
        $text = preg_replace('/\s+/', ' ', $sql) . ' ' . json_encode($bindings);
        foreach (array_keys($patterns) as $re) if (preg_match($re, $text)) return true;

        return false;
    }

    /** @return list<string> the GET routes of routes/web.php (the web group), without the leading slash */
    private function routes(): array
    {
        $out = [];
        foreach (Route::getRoutes() as $r) {
            if (!in_array('GET', $r->methods(), true) || !in_array('web', $r->gatherMiddleware(), true)) continue;
            $out[] = $r->uri();
        }
        sort($out);

        return array_values(array_unique($out));
    }

    /** The URL to call for $uri as $co, or null when it needs an id PARAMS doesn't give. */
    private function url(string $uri, string $co): ?string
    {
        if (str_contains($uri, '{')) {
            $params = $this->params($co);
            if (!isset($params[$uri])) {
                // An optional parameter alone: call the route without it.
                if (!preg_match('/\{\w+\}/', $uri)) $uri = preg_replace('#/?\{\w+\?\}#', '', $uri);
                else return null;
            } else {
                $uri = $params[$uri];
            }
        }
        $q = self::QUERY[$uri] ?? null;

        return '/' . ltrim($uri, '/') . ($q ? '?' . $q : '');
    }

    /**
     * Route parameter => the table whose seeded row of the viewer's company gives its id (`=value`: that literal).
     * Keyed by route, then by parameter name.
     */
    private const PARAMS = [
        'ads_manager/ad_account/{ad_account_id}' => ['ad_account_id' => 'ad_accounts.account_id'],
        'ads_manager/payment/reconcile/{statement}' => ['statement' => 'card_statements'],
        'astra/attachments/{id}' => ['id' => 'astra_attachments'],
        'astra/conversations/{id}' => ['id' => 'astra_conversations'],
        'astra/conversations/{id}/export' => ['id' => 'astra_conversations'],
        'boardroom/api/agents/{id}/lessons' => ['id' => 'br_agents'],
        'boardroom/api/meetings/{id}' => ['id' => 'br_meetings'],
        'botcake/psid/import/status/{runId}' => ['runId' => 'botcake_psid_import_runs'],
        'chat/{conversation}' => ['conversation' => 'chat_conversations'],
        'chat/{conversation}/messages/{message}/files/{index}' => ['conversation' => 'chat_conversations', 'message' => 'chat_messages', 'index' => '=0'],
        'chat/{conversation}/messages/{message}/voice' => ['conversation' => 'chat_conversations', 'message' => 'chat_messages'],
        // Spec 454: a data-deletion code (an app_settings row, no company table).
        'meta/data-deletion/{code}' => ['code' => '=0123456789abcdef0123'],
        'chatblast/broadcast/{id}/progress' => ['id' => 'chatblast_campaigns'],
        'chatblast/messages/{id}' => ['id' => 'chatblast_messages'],
        'chatbot/botcake-accounts/{id}/pages' => ['id' => '=1'],
        'chatbot/flows/{id}' => ['id' => 'chatbot_flows'],
        'chatbot/flows/{id}/graph' => ['id' => 'chatbot_flows'],
        'chatbot/flows/{id}/sheet-customers' => ['id' => 'chatbot_flows'],
        'chatbot/flows/{id}/versions' => ['id' => 'chatbot_flows'],
        'chatbot/replies/{id}' => ['id' => 'chatbot_replies'],
        'chatbot/sequences/{id}' => ['id' => 'chatbot_sequences'],
        'chatbot/sequences/{id}/subscribers' => ['id' => 'chatbot_sequences'],
        'chatbot/table-sources/{id}/columns' => ['id' => '=1'],
        // Spec 421: one page's editor (Shop L, Likha's page: Incepxion gets 404) and the screens' read API.
        'chatbot/pages/{page}' => ['page' => '=1001'],
        'chatbot/pages-api/{action}' => ['action' => '=list'],
        // Spec 462: the company logo, a temporary signed URL only (an unsigned call is refused before anything is read).
        'company/logo/{company}' => ['company' => '=likha'],
        'checklist/submission/{submission}/analysis-logs' => ['submission' => 'checklist_submissions'],
        'checklist/submission/{submission}/approval-logs' => ['submission' => 'checklist_submissions'],
        'encoder/checker_1/ai-checker/night/{step}/rows' => ['step' => 'night_run_steps'],
        'encoder/checker_1/ai-checker/row-state/{id}' => ['id' => 'macro_output'],
        'finance/supply/{supplier}' => ['supplier' => 'suppliers'],
        'gpt-ad-generator/history/{id}' => ['id' => 'gpt_ad_generations'],
        'gpt-ad-generator/prompt-history/{id}' => ['id' => 'gpt_prompts'],
        'gpt-ad-generator/video-analysis/{id}' => ['id' => 'gpt_video_analyses'],
        'gsheet_groups/deletion/{run}/status' => ['run' => 'gsheet_deletion_runs'],
        'gsheet_groups/{id}/values' => ['id' => 'gsheet_groups'],
        'jnt/checker/status/{run}' => ['run' => 'jnt_checker_runs'],
        'jnt/orders/batch/{runId}' => ['runId' => 'jnt_batch_runs'],
        'jnt/orders/batch/{runId}/status' => ['runId' => 'jnt_batch_runs'],
        'jnt/orders/debug/{shipmentId}' => ['shipmentId' => 'jnt_shipments'],
        'jnt/segregate-stickers/{runId}' => ['runId' => '=run-x'],
        'jnt/segregate-stickers/{runId}/download-zip' => ['runId' => '=run-x'],
        'jnt/segregate-stickers/{runId}/download/{file}' => ['runId' => '=run-x', 'file' => '=x.pdf'],
        'jnt/track-sync/status/{run}' => ['run' => 'jnt_track_sync_runs'],
        'jnt/waybills/files/download/{runId}/{filename}' => ['runId' => 'jnt_batch_runs', 'filename' => '=x.pdf'],
        'jnt/waybills/print-bulk/download/{runId}' => ['runId' => 'jnt_waybill_print_runs'],
        'jnt/waybills/print-bulk/run/{runId}' => ['runId' => 'jnt_waybill_print_runs'],
        'jnt/waybills/print-bulk/status/{runId}' => ['runId' => 'jnt_waybill_print_runs'],
        'jnt_upload/status/{uploadLog}' => ['uploadLog' => 'upload_logs'],
        'jnt_upload_v2/history/{runId}' => ['runId' => 'bulk_upload_runs'],
        'jnt_upload_v2/status/{runId}' => ['runId' => 'bulk_upload_runs'],
        'mes-download/{filename}' => ['filename' => '=x.pdf'],
        'orders/tally/{date}' => ['date' => '=2026-12-01'],
        'owner/private/snapshots/{id}' => ['id' => 'owner_private_snapshots'],
        'playbook/{problem}' => ['problem' => 'playbook_problems'],
        'playbook/{problem}/edit' => ['problem' => 'playbook_problems'],
        'prompt-generator/history/{id}' => ['id' => 'prompt_generations'],
    ];

    /** @return array<string, string> route => the path with the ids of $co's seeded rows */
    private function params(string $co): array
    {
        $out = [];
        foreach (self::PARAMS as $uri => $params) {
            $path = $uri;
            foreach ($params as $name => $source) {
                $value = str_starts_with($source, '=') ? substr($source, 1) : $this->idOf($source, $co);
                $path = str_replace('{' . $name . '}', rawurlencode((string) $value), $path);
            }
            $out[$uri] = $path;
        }

        return $out;
    }

    /** The id (or "table.column" value) of $co's seeded row of a table, seeding one when there is none yet. */
    private function idOf(string $source, string $co): string
    {
        [$table, $column] = array_pad(explode('.', $source, 2), 2, 'id');
        $this->ids[$co][$table] ??= $this->row($table, $co);

        return (string) DB::table($table)->where('id', $this->ids[$co][$table])->value($column);
    }

    /**
     * One row of $table for $co: its company columns (host_scope, a page column, a user column) say $co, every other
     * required column gets a plain value of its type. Shared tables get one row both companies use.
     */
    private function row(string $table, string $co, array $attrs = []): int
    {
        [$page, $pid] = $co === 'likha' ? ['Shop L', '1001'] : ['Shop I', '2001'];
        $user = $this->ids[$co]['user'];
        $row = [];
        $fks = \App\Support\CompanyMove\Catalog::tables()[$table][2] ?? [];
        foreach (\Illuminate\Support\Facades\Schema::getColumns($table) as $c) {
            $name = $c['name'];
            if ($name === 'id' || $c['auto_increment']) continue;
            $type = strtolower((string) $c['type_name']);
            $row[$name] = match (true) {
                $name === 'host_scope' => Company::hostValue($co),
                isset($fks[$name]) && $fks[$name] === 'users' => $user,
                isset($fks[$name]) && $fks[$name] !== $table && !$c['nullable'] => (int) $this->idOf($fks[$name], $co),
                in_array($name, ['page_name', 'page', 'PAGE'], true) => $page,
                $name === 'page_id' => $pid,
                in_array($name, ['user_id', 'created_by', 'uploaded_by', 'started_by', 'owner_id', 'uploaded_by_user_id'], true) => $user,
                $c['nullable'] || $c['default'] !== null => null,
                str_contains($type, 'int') || in_array($type, ['numeric', 'decimal', 'float', 'double', 'real'], true) => 1,
                str_contains($type, 'date') || str_contains($type, 'time') => '2026-12-01 10:00:00',
                str_contains($type, 'json') => '{}',
                default => 'x-' . $co,
            };
            if ($row[$name] === null && !in_array($name, ['host_scope'], true) && ($c['nullable'] || $c['default'] !== null)) unset($row[$name]);
        }
        if (array_key_exists('host_scope', $row) && $row['host_scope'] === null) unset($row['host_scope']);
        foreach (['created_at', 'updated_at'] as $t) if (\Illuminate\Support\Facades\Schema::hasColumn($table, $t)) $row[$t] = '2026-12-01 10:00:00';

        return (int) DB::table($table)->insertGetId(array_merge($row, $attrs));
    }

    /** Rows of both companies, different values per company. */
    private function seedBoth(): void
    {
        foreach (['likha', 'incepxion'] as $co) {
            $u = \App\Models\User::create(['name' => 'Owner ' . $co, 'email' => 'owner.' . $co . '@example.test', 'password' => 'secret-password']);
            \App\Models\AppSetting::set(Company::USER_PREFIX . $u->id, $co);
            $this->ids[$co] = ['user' => (int) $u->id];
        }
        Company::flush();
        foreach (['Shop L' => '1001', 'Shop I' => '2001', 'Shop I2' => '2002'] as $page => $pid) {
            PageSetting::create(['page_name' => $page, 'provider' => 'botcake', 'key' => 'page_id', 'value' => $pid, 'active' => true]);
            PageSetting::create(['page_name' => $page, 'provider' => 'botcake', 'key' => 'token', 'value' => 'tok-' . $pid, 'active' => true]);
        }
        \App\Models\BotcakeChat::forgetPageMap();
        Company::flush();
        $flow = DB::table('chatbot_flows')->insertGetId(['name' => 'Shared flow', 'graph' => json_encode(['nodes' => [], 'edges' => []]), 'created_at' => now(), 'updated_at' => now()]);
        foreach (['Shop L', 'Shop I'] as $page) {
            PageSetting::create(['page_name' => $page, 'provider' => 'chatbot', 'key' => 'flow_id', 'value' => (string) $flow, 'active' => true]);
        }
        foreach (['likha', 'incepxion'] as $co) {
            foreach (['cod_fee_rate' => 0.02, 'cod_fee_vat_rate' => 0.12, 'shipping_fee_per_order' => 36] as $key => $value) {
                DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $value, 'effective_date' => '2026-01-01',
                    'host_scope' => $co, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        foreach (['likha' => ['Shop L', 'Sender L', '100', null, '1001'], 'incepxion' => ['Shop I', 'Sender I', '250', 'incepxion', '2001']] as $co => [$page, $sender, $cod, $host, $pid]) {
            $mo = $this->macro($page, ['ITEM_NAME' => 'Item ' . $page, 'COD' => $cod, 'ts_date' => '2026-12-01', 'waybill' => 'S-' . $page]);
            $this->jnt($sender, ['waybill_number' => 'S-' . $page, 'status' => 'Delivered', 'cod' => $cod,
                'signingtime' => '2026-12-01 10:00:00', 'total_shipping_cost' => 36]);
            DB::table('likha_orders')->insert(['date' => '2026-12-01', 'page_name' => $page, 'name' => 'Buyer ' . $page, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('ads_manager_reports')->insert(['day' => '2026-12-01', 'page_name' => $page, 'campaign_name' => 'C ' . $page,
                'ad_id' => 'ad-' . $page, 'amount_spent_php' => $cod, 'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
            $supplier = DB::table('suppliers')->insertGetId(['name' => 'Supplier ' . $co, 'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('supply_payments')->insert(['supplier_id' => $supplier, 'amount' => $cod, 'paid_date' => '2026-12-01', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('ai_checker_logs')->insert(['page' => $page, 'macro_output_id' => $mo, 'outcome' => 'fixed', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00']);
            DB::table('botcake_chats')->insert(['page_id' => $pid, 'page_name' => $page, 'psid' => '9' . $pid, 'name' => 'Customer ' . $page, 'received_at' => '2026-12-01 09:00:00']);
            $this->ids[$co] += ['chatbot_flows' => $flow, 'suppliers' => $supplier, 'macro_output' => $mo];
        }
    }

}
