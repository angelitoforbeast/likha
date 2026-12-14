<?php

namespace Tests\Feature\Company\S381;

use App\Services\Chatblast;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 381 L11: chatblast messages are shared, so a message still used by another company's sequence stays undeletable
 * (and its edits are still checked against every sequence), but the errors name only the viewer's own sequences.
 */
class L11SequenceNamesTest extends JntCompanyTestCase
{
    private int $message;

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->message = (int) DB::table('chatblast_messages')->insertGetId(['name' => 'Shared msg', 'versions' => json_encode(['Hello']),
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function sequence(string $name, ?string $host, int $steps = 1): void
    {
        DB::table('chatblast_campaigns')->insert(['kind' => 'seq-' . $name, 'name' => $name, 'statuses' => '[]', 'window_days' => 3,
            'days' => json_encode(array_fill(0, $steps, ['Hello'])), 'step_messages' => json_encode(array_fill(0, $steps, $this->message)),
            'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_S_381_1_L11_delete_error_names_only_the_viewers_sequences(): void
    {
        $this->sequence('Seq L', null);
        $this->sequence('Seq I', 'incepxion');

        $this->signIn('likha');
        $l = (string) $this->deleteJson('/chatblast/messages/' . $this->message)->assertStatus(422)->json('error');
        $this->assertStringContainsString('Seq L', $l);
        $this->assertStringNotContainsString('Seq I', $l);
        $this->assertStringContainsString('1 sequence of another company', $l);

        $this->signIn('incepxion');
        $i = (string) $this->deleteJson('/chatblast/messages/' . $this->message)->assertStatus(422)->json('error');
        $this->assertStringContainsString('Seq I', $i);
        $this->assertStringNotContainsString('Seq L', $i);
        $this->assertDatabaseHas('chatblast_messages', ['id' => $this->message]);
    }

    public function test_S_381_1_L11_only_another_companys_sequence_still_blocks_the_delete_without_its_name(): void
    {
        $this->sequence('Seq I', 'incepxion');

        $this->signIn('likha');
        $l = (string) $this->deleteJson('/chatblast/messages/' . $this->message)->assertStatus(422)->json('error');
        $this->assertStringNotContainsString('Seq I', $l);
        $this->assertStringContainsString('1 sequence of another company', $l);
        $this->assertDatabaseHas('chatblast_messages', ['id' => $this->message]);
    }

    public function test_S_381_1_L11_edit_error_does_not_name_another_companys_sequence(): void
    {
        $this->sequence('Seq I', 'incepxion', Chatblast::MAX_DAYS + 1); // too many days: any edit of the message is refused

        $this->signIn('likha');
        $e = (string) $this->postJson('/chatblast/messages/' . $this->message . '/text', ['version' => 'A', 'text' => 'Hi'])->assertStatus(422)->json('error');
        $this->assertStringNotContainsString('Seq I', $e);
        $this->assertStringContainsString('A sequence of another company', $e);
    }

    public function test_S_381_3_L11_one_company_error_is_unchanged(): void
    {
        DB::table('page_settings')->where('page_name', 'like', 'Shop I%')->delete();
        $this->sequence('Seq L', null);
        $this->sequence('Seq L2', null);
        $this->signIn('likha');
        $this->assertSame('Still used by Seq L, Seq L2; change that step first.',
            $this->deleteJson('/chatblast/messages/' . $this->message)->assertStatus(422)->json('error'));
    }
}
