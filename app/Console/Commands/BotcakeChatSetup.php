<?php

namespace App\Console\Commands;

use App\Services\BotcakeChatBlock;
use App\Services\Chatbot\PageCompany;
use App\Services\PageSettings;
use Illuminate\Console\Command;

/**
 * Isinusulat sa Default Reply ng page ang "Chat to site" block at ipina-publish ito nang walang limit (BotcakeChatBlock,
 * kapareho ng On sa /chatbot). Pangalan at lagay lang ang ipinapakita, hindi kailanman ang key.
 */
class BotcakeChatSetup extends Command
{
    protected $signature = 'botcake:chat-setup
        {page? : The page name (as in page settings) or its Botcake page ID}
        {--all : Every page that has a Botcake ID and token}
        {--rotate : Make a new key even when the page has one}
        {--dry-run : Show what would be done; write nothing}
        {--confirm : Needed with --all when it is not a dry run}';

    protected $description = 'Write the "Chat to site" Default Reply block with each page\'s own chat key, and publish it';

    private const PLAN = ['create' => 'create a key', 'rotate' => 'rotate the key', 'keep' => 'keep the key'];
    private const DONE = ['create' => 'key created', 'rotate' => 'key rotated', 'keep' => 'key kept'];

    public function handle(PageSettings $settings, BotcakeChatBlock $chatBlock): int
    {
        $page = trim((string) $this->argument('page'));
        $all = (bool) $this->option('all');
        $dry = (bool) $this->option('dry-run');
        $rotate = (bool) $this->option('rotate');
        if ($page === '' && !$all) {
            $this->error('Name a page, or use --all.');
            return self::FAILURE;
        }
        if ($all && !$dry && !$this->option('confirm')) {
            $this->error('--all writes the Default Reply of every page: run it with --dry-run first, then add --confirm.');
            return self::FAILURE;
        }

        $targets = [];
        foreach ($settings->allCompaniesPagesWith('botcake', ['page_id', 'token']) as $name) {
            $pageId = trim((string) $settings->get($name, 'botcake', 'page_id'));
            if ($all || $settings->pageKey($name) === $settings->pageKey($page) || $pageId === $page) $targets[$name] = $pageId;
        }
        if (!$targets) {
            $this->error('No page with a Botcake ID and token matches.');
            return self::FAILURE;
        }

        $failed = 0;
        // Spec 368d B2: each page is set up as its company (its site address and keys); a page with no company (D9) or of
        // an inactive company (D6) is skipped and counted (PageCompany). One company: every page, as today.
        $companies = PageCompany::each(array_map('strval', array_keys($targets)));
        foreach ($targets as $name => $pageId) {
            $name = (string) $name;
            if (!isset($companies[$name])) {
                $this->line("{$name} ({$pageId}): skipped, " . PageCompany::skipReason($name));
                continue;
            }
            if (PageCompany::run($companies[$name], fn () => $this->one($chatBlock, $settings, $name, $pageId, $all, $dry, $rotate))) $failed++;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** One page, as its company. @return bool true when it failed */
    private function one(BotcakeChatBlock $chatBlock, PageSettings $settings, string $name, string $pageId, bool $all, bool $dry, bool $rotate): bool
    {
        // --all: ang page na in-Off ng CEO sa /chatbot ay hindi binubuhay ulit (ang isang page na tahasang pinangalanan ay oo).
        if ($all && $settings->get($name, 'chatbot', 'active') === '0') {
            $this->line("{$name} ({$pageId}): bot is Off, skipped");
            return false;
        }
        if ($dry) {
            $this->line("{$name} ({$pageId}): would " . self::PLAN[$chatBlock->keyPlan($name, $rotate)] . ', write the Chat to site block and publish the Default Reply');
            return false;
        }

        $r = $chatBlock->turnOn($name, $rotate);
        if ($r['ok']) {
            $this->line("{$name} ({$pageId}): " . self::DONE[$r['key']] . ', block written and published');
            return false;
        }
        $this->line("{$name} ({$pageId}): " . ($r['step'] === 'publish'
            ? 'block written and key saved, but publishing failed. ' . $r['error']
            : 'failed. ' . $r['error'] . ' Key unchanged.'));

        return true;
    }
}
