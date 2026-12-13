<?php

namespace Tests\Feature\CompanyMove;

use App\Support\CompanyMove\SourceAppKey;
use Illuminate\Support\Facades\Artisan;

/**
 * Spec 372, rehearsal only: --hold-encrypted lets a rehearsal on a copy run without the source key (no copy of Likha's
 * APP_KEY on a throwaway box): encrypted values are written as NULL ('' where NOT NULL), app_settings ones not written,
 * and counted. Refused without --target-is-copy or without the target's company_move.is_copy = 1. Without the flag the
 * missing key refuses as before.
 */
class HoldEncryptedTest extends MoveTestCase
{
    private const O = self::OFFSET;

    private int $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user($this->src(), 1, 'one@likha.test', ['password_plain' => $this->sourceEncrypt('pw-1')]);
        $this->user($this->src(), 2, 'two@likha.test');
        $this->page($this->src(), 'Likha Shop', 'botcake', 'page_id', '111');
        $this->page($this->src(), 'Likha Shop', 'botcake', 'api_key', $this->sourceEncrypt('k-1'), ['is_secret' => true]);
        $this->setting($this->src(), 'company.likha.some_token', $this->sourceEncrypt('t-1'));
        $this->setting($this->src(), 'company.likha.plain_one', 'x');
        // an agent only Likha has (a credential of an agent the target shares is left out: see below)
        $agent = $this->src()->table('br_agents')->insertGetId(['handle' => 'LIKHA-OPS', 'display_name' => 'Likha Ops']);
        $this->agent = $agent;
        $this->src()->table('br_credentials')->insert(['id' => 1, 'agent_id' => $agent, 'provider' => 'openai', 'label' => 'main', 'secret_encrypted' => $this->sourceEncrypt('sk-1'), 'last4' => 'ab12']);
        // the rehearsal box: no 371 key file
        unlink($this->keyFile);
        SourceAppKey::flush('likha');
    }

    private function run_(array $args): array
    {
        $code = Artisan::call('company:move', ['--from' => 'likha'] + $args);

        return [$code, str_replace("\r", '', Artisan::output())];
    }

    public function test_the_flag_is_refused_without_target_is_copy_and_without_the_copy_marker(): void
    {
        [$code, $out] = $this->run_(['--plan' => true, '--hold-encrypted' => true]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Refused: --hold-encrypted is for a rehearsal on a copy only; give it with --target-is-copy.', $out);

        [$code, $out] = $this->run_(['--phase' => 'setup', '--hold-encrypted' => true, '--confirm-live' => 'abc']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('give it with --target-is-copy', $out);

        $this->tgt()->table('app_settings')->where('key', 'company_move.is_copy')->delete();
        [$code, $out] = $this->run_(['--phase' => 'setup', '--target-is-copy' => true, '--hold-encrypted' => true]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Refused: --hold-encrypted, but the target has no app_settings company_move.is_copy = 1', $out);
        $this->assertSame(0, $this->tgt()->table('users')->where('id', '>', self::O)->count());
    }

    public function test_with_the_source_key_setup_moves_the_boardroom_credentials_encrypted_again(): void
    {
        file_put_contents($this->keyFile, $this->sourceKey . "\n");
        SourceAppKey::flush('likha');

        [$code, $out] = $this->run_(['--phase' => 'setup', '--target-is-copy' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('held', $out);
        $stored = $this->tgt()->table('br_credentials')->where('id', self::O + 1)->value('secret_encrypted');
        $this->assertSame('sk-1', decrypt($stored, false)); // the target's key now
        // its agent: Likha's own agent, moved (id + offset), never one of the target's
        $this->assertSame(self::O + $this->agent, (int) $this->tgt()->table('br_credentials')->where('id', self::O + 1)->value('agent_id'));
        $this->assertSame('LIKHA-OPS', $this->tgt()->table('br_agents')->where('id', self::O + $this->agent)->value('handle'));
    }

    public function test_without_the_flag_the_missing_key_still_refuses(): void
    {
        [$code, $out] = $this->run_(['--plan' => true]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('users.password_plain holds 1 encrypted values and the source app key of likha is missing', $out);
        $this->assertStringContainsString('page_settings.value holds 1 encrypted values and the source app key of likha is missing', $out);
        $this->assertStringContainsString('br_credentials.secret_encrypted holds 1 encrypted values and the source app key of likha is missing', $out);
        $this->assertStringContainsString('app_settings.value holds 1 encrypted values and the source app key of likha is missing', $out);

        [$code, $out] = $this->run_(['--phase' => 'setup', '--target-is-copy' => true]);
        $this->assertSame(1, $code);
        $this->assertSame(0, $this->tgt()->table('users')->where('id', '>', self::O)->count());
    }

    public function test_a_credential_of_a_shared_agent_is_left_out_not_held_and_not_refused(): void
    {
        // owner, 2026-12-14 ("1 muna"): the boardroom stays global; Likha's CEO/CTO/COO/REVIEWER map onto the target's
        $shared = $this->src()->table('br_agents')->orderBy('id')->limit(4)->get(['id', 'handle']);
        $this->assertCount(4, $shared, 'the template has agents on both sides');
        foreach ($shared as $i => $a) {
            $this->src()->table('br_credentials')->insert(['id' => 10 + $i, 'agent_id' => $a->id, 'provider' => 'openai', 'secret_encrypted' => $this->sourceEncrypt('sk-shared-' . $i)]);
        }
        // 372l: a credential whose agent is gone on the source is an orphan, not a shared agent's
        $this->src()->statement('PRAGMA foreign_keys = OFF');
        $this->src()->table('br_credentials')->insert(['id' => 20, 'agent_id' => 999999, 'provider' => 'openai', 'secret_encrypted' => $this->sourceEncrypt('sk-orphan')]);

        [$code, $out] = $this->run_(['--plan' => true, '--target-is-copy' => true, '--hold-encrypted' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('note: br_credentials: 4 left out (agent shared with incepxion), 1 left out (orphan agent_id: no such br_agents row)', $out);
        // the Likha-only agent's credential is still held; the 4 left out are not counted as held
        $this->assertStringContainsString('note: br_credentials.secret_encrypted: 1 encrypted value(s) held', $out);
        $this->assertStringNotContainsString('- br_credentials', $out);

        [$code, $out] = $this->run_(['--phase' => 'setup', '--target-is-copy' => true, '--hold-encrypted' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("\nbr_credentials: 4 left out (agent shared with incepxion), 1 left out (orphan agent_id: no such br_agents row)\n", $out);
        $this->assertStringContainsString('br_credentials.secret_encrypted: 1 encrypted value(s) held', $out);
        // only the Likha-only agent's credential is moved, under Likha's own agent; the target's agents keep theirs
        $this->assertSame([self::O + 1], $this->tgt()->table('br_credentials')->where('id', '>', self::O)->pluck('id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(0, $this->tgt()->table('br_credentials')->whereIn('agent_id', $shared->pluck('id')->all())->where('id', '>', self::O)->count());

        // --verify counts them too: left out, not a difference
        [$code, $out] = $this->run_(['--verify' => true, '--target-is-copy' => true, '--hold-encrypted' => true, '--table' => ['br_credentials']]);
        $this->assertStringContainsString("\nbr_credentials: 4 left out (agent shared with incepxion), 1 left out (orphan agent_id: no such br_agents row)\n", $out);
    }

    public function test_with_the_flag_encrypted_values_are_held_and_counted_and_everything_else_is_copied(): void
    {
        [$code, $out] = $this->run_(['--plan' => true, '--target-is-copy' => true, '--hold-encrypted' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('note: users.password_plain: 1 encrypted value(s) held (no source key, rehearsal): written as NULL', $out);
        $this->assertStringContainsString('note: br_credentials.secret_encrypted: 1 encrypted value(s) held', $out);
        $this->assertStringContainsString('note: app_settings.value: 1 encrypted value(s) held (no source key, rehearsal): those settings are not written', $out);

        $all = '';
        foreach (['setup', 'recent', 'history'] as $phase) {
            [$code, $out] = $this->run_(['--phase' => $phase, '--target-is-copy' => true, '--hold-encrypted' => true]);
            $this->assertSame(0, $code, $phase . ': ' . $out);
            $all .= $out;
            if ($phase === 'setup') {
                // br_credentials is setup (owner, 2026-12-13): the boardroom agents work right after activation
                $this->assertSame('', $this->tgt()->table('br_credentials')->where('id', self::O + 1)->value('secret_encrypted'));
                $this->assertStringContainsString('br_credentials.secret_encrypted: 1 encrypted value(s) held (no source key, rehearsal)', $out);
            }
        }
        $this->assertStringContainsString('users.password_plain: 1 encrypted value(s) held (no source key, rehearsal)', $all);
        $this->assertStringContainsString('page_settings.value: 1 encrypted value(s) held (no source key, rehearsal)', $all);
        $this->assertStringContainsString('br_credentials.secret_encrypted: 1 encrypted value(s) held (no source key, rehearsal)', $all);
        $this->assertStringContainsString('app_settings.value: 1 encrypted value(s) held (no source key, rehearsal)', $all);
        foreach (['pw-1', 'k-1', 't-1', 'sk-1'] as $secret) $this->assertStringNotContainsString($secret, $all);

        $t = $this->tgt();
        // held: NULL, '' where the column takes no NULL, the setting not written
        $this->assertNull($t->table('users')->where('id', self::O + 1)->value('password_plain'));
        $this->assertNull($t->table('page_settings')->where('page_name', 'Likha Shop')->where('key', 'api_key')->value('value'));
        $this->assertSame('', $t->table('br_credentials')->where('id', self::O + 1)->value('secret_encrypted'));
        $this->assertSame(0, $t->table('app_settings')->where('key', 'company.likha.some_token')->count());
        // everything else as in a real move
        $this->assertSame(['one@likha.test', 'two@likha.test'], $t->table('users')->where('id', '>', self::O)->orderBy('id')->pluck('email')->all());
        $this->assertSame('111', $t->table('page_settings')->where('page_name', 'Likha Shop')->where('key', 'page_id')->value('value'));
        $this->assertSame(['openai', 'main', 'ab12'], array_values((array) $t->table('br_credentials')->where('id', self::O + 1)->first(['provider', 'label', 'last4'])));
        $this->assertSame('x', $t->table('app_settings')->where('key', 'company.likha.plain_one')->value('value'));

        [$code, $out] = $this->run_(['--verify' => true, '--target-is-copy' => true, '--hold-encrypted' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Verify: every copied table matches.', $out);
        $this->assertStringContainsString('users.password_plain: 1 encrypted value(s) held (no source key, rehearsal)', $out);
        $this->assertStringContainsString('br_credentials.secret_encrypted: 1 encrypted value(s) held (no source key, rehearsal)', $out);
        $this->assertStringContainsString('page_settings.value: 1 encrypted value(s) held (no source key, rehearsal)', $out);
        $this->assertStringContainsString('app_settings.value: 1 encrypted value(s) held (no source key, rehearsal)', $out);
        $this->assertMatchesRegularExpression('/^users\s+OK /m', $out);
        $this->assertMatchesRegularExpression('/^br_credentials\s+OK /m', $out);
    }
}
