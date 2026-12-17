<?php

namespace Tests\Feature\Roles4195;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/../Chatblast/ChatblastTestCase.php';

/**
 * Spec 419-5 addendum: after the rename (Marketing -> Marketing Staff 1) a Marketing Staff 1 person keeps the Setup
 * controls on /chatbot/pages, as "Marketing" had them; the old spelling still has them; a role outside the list doesn't.
 */
class ChatbotSetupRoleTest extends ChatblastTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
        ]]);
        if (!Schema::hasTable('nav_links')) {
            Artisan::call('migrate', ['--path' => 'database/migrations/2026_05_18_140000_create_nav_links_and_visibility_tables.php', '--force' => true]);
        }
        $id = DB::table('nav_links')->insertGetId([
            'key' => 'chatblast', 'label' => 'Chatblast', 'route_url' => '/chatblast', 'icon' => 'fa-solid fa-link', 'active_pattern' => 'chatblast*',
            'is_active' => true, 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (['Marketing Staff 1', 'Marketing', 'QA'] as $role) {
            DB::table('nav_link_role_visibility')->insert(['nav_link_id' => $id, 'role' => $role, 'is_visible' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function test_419_5_marketing_staff_1_gets_the_setup_controls_on_chatbot_pages(): void
    {
        $this->actingAs($this->user('Marketing Staff 1', 'staff1@example.test'))->get('/chatbot/pages')->assertOk()->assertViewHas('canSetUp', true);
    }

    public function test_419_5_the_old_spelling_keeps_them_and_another_role_does_not_get_them(): void
    {
        $this->actingAs($this->user('Marketing', 'old@example.test'))->get('/chatbot/pages')->assertOk()->assertViewHas('canSetUp', true);
        $this->actingAs($this->user('QA', 'qa@example.test'))->get('/chatbot/pages')->assertOk()->assertViewHas('canSetUp', false);
    }
}
