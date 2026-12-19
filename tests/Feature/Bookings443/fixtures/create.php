<?php

/**
 * Spec 443: makes the NEW flow "Booking loop – Tech Flask Ph" in company likha from flow.json, published, as
 * "Create booking flow" makes one (BookingFlow::create: the flow row, published_at, one chatbot_flow_versions row), but it
 * links NO page and changes no other flow. A flow with that name already there is left as it is (nothing is written) and
 * its id is printed.
 *
 * Usage, on the server, from anywhere:
 *   php create.php <app root, e.g. /var/www/likha> [path to flow.json, default: next to this file]
 * Prints "CREATED <id>" or "EXISTS <id>" (exit 0), or the reason it refused (exit 1).
 */

use App\Models\ChatbotFlow;
use App\Services\Chatbot\FlowGraph;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const BOOKING_LOOP_NAME = 'Booking loop – Tech Flask Ph';
const BOOKING_LOOP_NOTE = 'Booking loop (spec 443)';
const BOOKING_LOOP_COMPANY = 'likha';

/** @return array{flow: ChatbotFlow, created: bool} */
function bookingLoopCreate(string $json, ?int $userId = null): array
{
    $raw = json_decode($json, true);
    if (!is_array($raw)) throw new InvalidArgumentException('flow.json is not JSON.');
    // The flow editor's own checks: the save (clean) and Publish (publishProblems).
    $graph = FlowGraph::clean($raw);
    if ($problem = FlowGraph::publishProblems($graph)) throw new InvalidArgumentException('Publish refuses it: ' . $problem);

    return Company::as(BOOKING_LOOP_COMPANY, fn () => DB::transaction(function () use ($graph, $userId) {
        if ($have = ChatbotFlow::where('name', BOOKING_LOOP_NAME)->lockForUpdate()->orderBy('id')->first()) return ['flow' => $have, 'created' => false];
        $flow = ChatbotFlow::create(['name' => BOOKING_LOOP_NAME, 'graph' => $graph, 'updated_by' => $userId]);
        $flow->forceFill(['published_at' => now()] + (Schema::hasColumn('chatbot_flows', 'published_by') ? ['published_by' => $userId] : []))->save();
        if (Schema::hasTable('chatbot_flow_versions')) {
            DB::table('chatbot_flow_versions')->insert(['flow_id' => $flow->id, 'graph' => json_encode($graph), 'note' => BOOKING_LOOP_NOTE, 'published_by' => $userId, 'created_at' => now()]);
        }

        return ['flow' => $flow->fresh(), 'created' => true];
    }));
}

if (!defined('BOOKING_LOOP_NO_RUN')) {
    $root = rtrim((string) ($argv[1] ?? ''), '/\\');
    $file = (string) ($argv[2] ?? __DIR__ . '/flow.json');
    if ($root === '' || !is_file($root . '/artisan')) {
        fwrite(STDERR, "Usage: php create.php <app root> [flow.json]\n");
        exit(1);
    }
    if (!is_file($file)) {
        fwrite(STDERR, "No flow.json at {$file}\n");
        exit(1);
    }
    require $root . '/vendor/autoload.php';
    $app = require $root . '/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    if (!Company::valid(BOOKING_LOOP_COMPANY)) {
        fwrite(STDERR, 'Company "' . BOOKING_LOOP_COMPANY . "\" is not a company of this server.\n");
        exit(1);
    }
    try {
        $r = bookingLoopCreate((string) file_get_contents($file));
    } catch (InvalidArgumentException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
    echo ($r['created'] ? 'CREATED ' : 'EXISTS ') . $r['flow']->id . ' "' . $r['flow']->name . '" published_at=' . $r['flow']->published_at . "\n";
}
