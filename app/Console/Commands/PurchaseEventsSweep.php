<?php

namespace App\Console\Commands;

use App\Services\OrderEncode\PurchaseEvents;
use Illuminate\Console\Command;

/**
 * Spec 327: ang mga Purchase event na oras na (susunod na subok, nawalang job, naputol na tawag, tapos na pause), hanggang 200
 * kada takbo. Kapag nakapatay ang site, walang pinapadala: ang mga naghihintay ay nagiging skipped:off.
 */
class PurchaseEventsSweep extends Command
{
    protected $signature = 'purchase-events:sweep';
    protected $description = 'Queue the purchase events that are due, free interrupted calls, and stop waiting ones when a switch is off (spec 327)';

    public function handle(): int
    {
        // Ang serbisyo ang humahawak ng sarili nitong error; pati ang pagbuo nito ay hindi nagpapabagsak ng schedule.
        $r = PurchaseEvents::swept();
        if (array_sum($r) > 0) $this->info(implode(', ', array_map(fn ($k, $n) => $n . ' ' . $k, array_keys($r), $r)) . '.');

        return self::SUCCESS;
    }
}
