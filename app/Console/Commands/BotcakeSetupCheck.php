<?php

namespace App\Console\Commands;

use App\Services\BotcakePageSetup;
use App\Services\Chatblast;
use App\Services\ChatblastReady;
use App\Services\ChatblastSetupCheck;
use App\Services\Chatbot\PageCompany;
use App\Services\PageSettings;
use Illuminate\Console\Command;

/**
 * Ang setup check ng chatblast (flow, custom field at template ayon sa mga pangalan ng Setup box). Isang page, o lahat
 * (--all, gabi-gabi 21:30 Manila), o ang mga pinapadalhan ng chatblast lang (--chatblast, kada 10 minuto: walang
 * isinusulat kapag pareho ang nahanap at ang resulta, pati ang oras ng check at ng token status). --dry-run: ipinapakita lang kada page ang kasalukuyang ID, ang nahanap, ang resulta at
 * kung magbabago ang Ready; walang isinusulat at walang token test na itinatala.
 */
class BotcakeSetupCheck extends Command
{
    protected $signature   = 'botcake:setup-check {page? : One page name} {--all : Every page with a Botcake ID and token} {--chatblast : Only the pages chatblast sends for; writes only what changed}{--dry-run : Show what would change; write nothing}';
    protected $description = 'Set the chatblast flow and message field by the Setup box names, and check the template, per page';

    public function handle(PageSettings $settings, ChatblastSetupCheck $check, BotcakePageSetup $setup, ChatblastReady $ready, Chatblast $chatblast): int
    {
        $page = trim((string) $this->argument('page'));
        $quiet = (bool) $this->option('chatblast');
        if ($page === '' && !$this->option('all') && !$quiet) { $this->error('Name a page, or use --all or --chatblast.'); return self::FAILURE; }
        $pages = $page !== '' ? [$page] : ($this->option('all') ? $settings->allCompaniesPagesWith('botcake', ['page_id', 'token']) : $chatblast->sendingPages());
        $names = $check->names();
        $this->line('Names: flow "' . $names['flow'] . '", field "' . $names['field'] . '", template "' . $names['template'] . '"' . ($this->option('dry-run') ? ' (dry run: nothing is written)' : ''));

        $rows = [];
        // Spec 368d B2: each page is checked as its company (its setup names, keys and config); a page with no company
        // (D9) or of an inactive company (D6) is skipped and counted (PageCompany). One company: every page, as today.
        $companies = PageCompany::each($pages);
        foreach ($pages as $p) {
            if (!isset($companies[$p])) {
                $rows[] = [$p, '', '', 'skipped: ' . PageCompany::skipReason($p), ''];
                continue;
            }
            $rows[] = PageCompany::run($companies[$p], function () use ($p, $settings, $check, $setup, $ready, $quiet) {
                if ($this->option('dry-run')) {
                    $r = $check->run($p, null, null, true);
                    $before = $ready->tested($p);
                    $d = $check->delivery($p);
                    $blockedByDelivery = ($d['status'] ?? '') === 'not_delivered' && (string) ($d['flow_id'] ?? '') === (string) ($r['flow']['id'] ?? '');
                    $after = $r['status'] !== 'checked' ? $before : ($r['ok'] && !$blockedByDelivery && ($before || $this->systemWouldSet($settings, $p, $r)));

                    return [$p, $this->id($r['flow'] ?? []), $this->id($r['field'] ?? []), $this->result($r), ($before ? 'Ready' : 'not Ready') . ($after !== $before ? ' → ' . ($after ? 'Ready' : 'not Ready') : '')];
                }
                $res = $setup->check($p, $quiet);
                $r = $res['check'] ?? ['status' => $res['status'] === 'ok' ? 'error' : $res['status'], 'error' => $res['error'] ?? ('token ' . $res['status'])];

                return [$p, $this->id($r['flow'] ?? []), $this->id($r['field'] ?? []), $this->result($r), $ready->tested($p) ? 'Ready' : 'not Ready'];
            });
        }
        $this->table(['Page', 'Flow (current → found)', 'Field (current → found)', 'Result', 'Ready'], $rows);

        return self::SUCCESS;
    }

    /** Ang check ang susulat ng flow at field (system) kapag iba ang nahanap, o kapag system na ang naroon. */
    private function systemWouldSet(PageSettings $settings, string $page, array $r): bool
    {
        foreach (['flow.shipping' => $r['flow'], 'field.message' => $r['field']] as $key => $x) {
            if (($x['current'] ?? '') === ($x['id'] ?? '')) {
                $row = $settings->pageQuery($page)->where('provider', 'botcake')->where('key', $key)->where('active', true)->orderByDesc('id')->first();
                if ($row?->created_by !== null) return false; // ang tao ang naglagay: kailangan pa rin ng test
            }
        }

        return true;
    }

    private function id(array $x): string
    {
        if (!$x) return '';
        $cur = ($x['current'] ?? '') !== '' ? $x['current'] : '—';

        return $cur . ' → ' . ($x['id'] ?? '—');
    }

    private function result(array $r): string
    {
        return match ($r['status'] ?? '') {
            'checked' => $r['ok'] ? '✔ check' : 'X ' . implode('; ', $r['x']),
            'skipped' => 'skipped: no Botcake ID or token',
            default => 'Check failed: ' . ($r['error'] ?? 'unknown'),
        };
    }
}
