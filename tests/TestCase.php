<?php

namespace Tests;

use App\Services\ServerStorage;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Spec 368: the company map and context are statics; a new app per test does not reset them.
        \App\Support\Company::reset();
        // Spec 368-1: the first two companies, as the 368 seed migration writes them, for tests without app_settings rows.
        config(['company.list' => [
            'likha' => ['name' => 'Likha', 'url' => 'https://likhaaitech.com', 'ref_prefix' => 'LIKHA'],
            'incepxion' => ['name' => 'Incepxion', 'url' => 'https://incepxion.pro', 'ref_prefix' => 'LIKHA'],
        ]]);

        // The storage banner on every <x-layout> page reads the disk of `/`; without this a page render would change
        // with the disk of the machine running the tests (a full disk shows the banner). The spec 242 tests bind
        // their own fake numbers. The server stats (spec 243) likewise never come from the machine running the tests.
        $this->app->instance(ServerStorage::class, new class extends ServerStorage {
            public function disk(): ?array
            {
                return null;
            }

            public function serverStats(): array
            {
                return self::emptyServerStats();
            }
        });
    }

    /**
     * Spec 317: the problems banner and the echo Bot Health are only computed by chatbot:problems-warm (the scheduler, every
     * minute); a page only reads what it stored. A test that seeds problems runs it here, where the scheduler would have.
     * Returns $this so it chains before a request.
     */
    protected function warmProblems(): static
    {
        app(\App\Services\Chatbot\ProblemsPanel::class)->warm();

        return $this;
    }

    /** The banner as a page would read it right after a chatbot:problems-warm run. */
    protected function warmedPanel(): ?array
    {
        $this->warmProblems();

        return app(\App\Services\Chatbot\ProblemsPanel::class)->panel();
    }
}
