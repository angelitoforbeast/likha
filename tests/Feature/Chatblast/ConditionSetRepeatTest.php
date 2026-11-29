<?php

namespace Tests\Feature\Chatblast;

use App\Services\Chatbot\BotcakeSendQueue;
use App\Services\Chatbot\ChatbotSequences;
use App\Services\Chatbot\CustomerFields;
use Illuminate\Support\Facades\DB;

/**
 * Spec 328: ang "Condition + Set field" ay inuulit (o hindi) gaya ng Condition na sinusundan ng Set field na set lang: ang
 * step ng sequence na naputol bago ang padala ay pinapatakbo ulit nang isang beses, at ang dalawang beses nang naputol ay
 * itinatala lang.
 */
class ConditionSetRepeatTest extends SequenceHandoffTestCase
{
    private const ROW = ['variable' => 'full_name', 'rule' => 'is_not_empty', 'value' => ''];

    private function box(string $then = 'set'): array
    {
        return ['type' => 'condition_set', 'config' => ['rows' => [['id' => 'rowid001', 'then' => $then, 'field' => 'question', 'text' => 'Hi {{first_name}}'] + self::ROW]],
            'port' => $then === 'set' ? 'set' : 'exit_rowid001'];
    }

    /** @return array<string, array<int, array>> ang mga node bago ang padala */
    private function shapes(): array
    {
        return [
            'two boxes' => [['type' => 'condition', 'config' => ['rows' => [self::ROW]], 'port' => 'row_1'],
                ['type' => 'set', 'config' => ['ops' => [['op' => 'set', 'field' => 'question', 'value' => 'Hi {{first_name}}']]]]],
            'set row' => [$this->box()],
            'exit row' => [$this->box('exit')],
        ];
    }

    public function test_S_328_3_2_the_box_is_repeatable_as_a_condition_and_a_set_only_box(): void
    {
        foreach ($this->shapes() as $name => $nodes) {
            foreach ($nodes as $n) $this->assertTrue(BotcakeSendQueue::repeatable($n), $name);
            $this->assertFalse(ChatbotSequences::preSendEffects($this->stepFlow(['Hi'], $nodes)->graph), $name);
        }
        $this->assertTrue(BotcakeSendQueue::repeatable(['type' => 'condition_set']), 'a step that is no longer in the graph');
        // Ang ibang node na kasama nito ay may epekto pa rin, gaya ng sa dalawang box.
        $append = ['type' => 'set', 'config' => ['ops' => [['op' => 'append', 'field' => 'n', 'value' => 'x']]]];
        $this->assertTrue(ChatbotSequences::preSendEffects($this->stepFlow(['Hi'], [$this->box(), $append])->graph));
    }

    public function test_S_328_3_2_an_interrupted_run_is_handled_the_same_way_as_with_the_two_boxes(): void
    {
        $out = [];
        $psid = 7000;
        foreach ($this->shapes() as $name => $nodes) {
            $seq = $this->sequence($name, [$this->stepFlow(['Hi'], $nodes)->id, [$this->stepFlow(['Two'])->id, 1, 'days']]);
            $once = (string) ++$psid;
            $twice = (string) ++$psid;
            foreach ([$once => 1, $twice => 2] as $p => $attempts) {
                $this->join($seq, (string) $p);
                $sub = $this->sub($seq, (string) $p);
                // Ang tanda na naiiwan ng namatay na job (hindi pa nagpapadala).
                DB::table('chatbot_sequence_subscriptions')->where('id', $sub->id)->update(['attempt' => ChatbotSequences::attemptValue(1,
                    substr((string) $sub->next_send_at, 0, 19), $attempts, false, now()->subMinutes(10)->getTimestamp())]);
            }
            $this->steps();
            $side = DB::table(BotcakeSendQueue::TABLE)->where('psid', $once)->pluck('context')->map(fn ($c) => json_decode($c, true)['side_effects'])->all();
            $this->settle(4);
            $out[$name] = ['side_effects' => $side, 'once' => $this->replies($once), 'twice' => $this->replies($twice),
                'steps' => [(int) $this->sub($seq, $once)->current_step, (int) $this->sub($seq, $twice)->current_step],
                'not rerun' => in_array('Sequence ' . $name . ' step 1 failed: ' . ChatbotSequences::NOT_RERUN, $this->events($twice), true),
                'field' => (new CustomerFields(1001, (int) $once))->get('question')];
        }

        $this->assertSame(['side_effects' => [false], 'once' => ['sent: Hi'], 'twice' => [], 'steps' => [2, 2], 'not rerun' => true, 'field' => 'Hi Ana'], $out['two boxes']);
        $this->assertSame($out['two boxes'], $out['set row']);
        $this->assertSame(array_merge($out['two boxes'], ['field' => null]), $out['exit row']);
    }
}
