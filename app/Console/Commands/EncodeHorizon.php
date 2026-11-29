<?php

namespace App\Console\Commands;

use App\Services\OrderEncode\EncodeScaling;
use Illuminate\Console\Command;

/**
 * Ang Horizon ng order encode at ng Astra nito (EncodeScaling), hiwalay sa Horizon ng chatbot. Kapag off ang switch ay hindi
 * ito nagsisimula: walang environment nito ang config noon, at ang "*" ay magsisimula ng ikalawang hanay ng worker ng chatbot.
 */
class EncodeHorizon extends Command
{
    protected $signature = 'encode:horizon';
    protected $description = 'Start the Horizon master of the order encode and Astra workers (ENCODE_SCALING standby or on)';

    public function handle(): int
    {
        $state = (string) config('queue.encode_scaling');
        if (!in_array($state, [EncodeScaling::STANDBY, EncodeScaling::ON], true)) {
            $this->error('ENCODE_SCALING is off: the encode and Astra workers are the Supervisor programs on the database queue. Nothing was started.');

            return self::FAILURE;
        }

        return (int) $this->call('horizon', ['--environment' => EncodeScaling::ENVIRONMENT]);
    }
}
