<?php

namespace App\Services\OrderEncode;

/**
 * Ang order encode at ang Astra nito sa mga worker ng Horizon na dumadami at kumokonti (Redis), na may isang switch para sa
 * apat na job (EncodeOrder, RunEncodeAstra, RunSpotAstra, RunNightAstraRow):
 * - off (default, pati ang anumang ibang halaga): ang database queue at ang mga Supervisor worker, gaya ng dati;
 * - standby: tumatakbo ang mga bagong worker pero sa database pa rin ang bagong job: ang tingin bago i-on, at ang pag-ubos ng
 *   Redis pagkatapos i-off;
 * - on: ang bagong job ay sa Redis. Ang "on" ay laging may kasamang mga worker sa parehong config, kaya walang queue na walang worker.
 * Ang state(), limits() at environments() ay tinatawag ng mga config file: walang facade at walang config() sa mga ito.
 */
final class EncodeScaling
{
    public const OFF = 'off';
    public const STANDBY = 'standby';
    public const ON = 'on';

    /** Ang sariling queue connection: ang "redis" ng chatbot ay may retry_after na 400 s, mas maikli sa 600 s na encode. */
    public const CONNECTION = 'redis-encode';

    /**
     * Ang sariling Horizon (`php artisan encode:horizon`), hiwalay sa chatbot: ang Horizon na pinapahinto ay naghihintay sa
     * lahat ng job nito bago magsimula ulit, kaya kung iisa lang, walang worker ang chatbot hanggang matapos ang huling Astra.
     */
    public const ENVIRONMENT = 'order-encode';

    /**
     * Mas mahaba sa pinakamahabang pool (620 s) at sa mga lock na naiiwan ng napatay na worker (Runner::CUSTOMER_LOCK_SECONDS
     * 660 s, RowLock::SECONDS 600 s): ang job na bumalik ay hindi sumasabay sa tumatakbo pa, at hindi naghihintay sa patay.
     */
    public const RETRY_AFTER = 900;

    /**
     * Isang queue kada pool, kaya hindi nauubos ng bulk (shadow, import, night run) ang worker ng live, at pabalik. min at max:
     * ang default (pansamantala, hanggang sa datos ng peak); ceiling: ang pinakamataas na tinatanggap. Ang kabuuan ng apat na
     * ceiling (28) ang hangganan ng lahat. Ang timeout ng pool ay 20 s na mas mahaba sa job: ang worker na pinapahinto ay
     * tinatapos muna ang job nito. Walang pangalan na simula ng iba: ayon sa pangalan binibilang ng Horizon ang mga worker.
     */
    public const POOLS = [
        'encode-live' => ['queue' => 'encode-live', 'min' => 2, 'max' => 6, 'ceiling' => 12, 'timeout' => 620, 'tries' => 2],
        'encode-bulk' => ['queue' => 'encode', 'min' => 1, 'max' => 1, 'ceiling' => 4, 'timeout' => 620, 'tries' => 2],
        'astra-live' => ['queue' => 'astra-live', 'min' => 2, 'max' => 4, 'ceiling' => 8, 'timeout' => 560, 'tries' => 3],
        'astra-bulk' => ['queue' => 'astra', 'min' => 2, 'max' => 2, 'ceiling' => 4, 'timeout' => 560, 'tries' => 3],
    ];

    /** Ang halaga ng switch; ang hindi kilala ay off. */
    public static function state(mixed $value): string
    {
        $value = is_string($value) ? strtolower(trim($value)) : '';

        return in_array($value, [self::STANDBY, self::ON], true) ? $value : self::OFF;
    }

    /** Ang connection ng job ngayon; $today ay ang dati nito (null = ang default na connection). */
    public static function connection(?string $today): ?string
    {
        return config('queue.encode_scaling') === self::ON ? self::CONNECTION : $today;
    }

    /**
     * Ang min at max ng isang pool mula sa env. Ang hindi buong numero, zero o negatibo ay ang default nito; kapag mas mababa
     * ang max sa min, ang dalawang default; ang lampas sa ceiling ay ang ceiling.
     * @return array{0: int, 1: int}
     */
    public static function limits(string $pool, mixed $min, mixed $max): array
    {
        $d = self::POOLS[$pool];
        $read = function (mixed $v, int $default): int {
            $n = filter_var(is_string($v) ? trim($v) : $v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            return is_int($n) ? $n : $default;
        };
        [$min, $max] = [$read($min, $d['min']), $read($max, $d['max'])];
        if ($max < $min) [$min, $max] = [$d['min'], $d['max']];

        return [min($min, $d['ceiling']), min($max, $d['ceiling'])];
    }

    /**
     * Ang environment ng Horizon ng encode, para sa config/horizon.php; walang laman kapag off. Nauuna ito sa "*", na tugma sa
     * anumang pangalan. Ang mga supervisor sa $others ay 0 ang process dito: idinadagdag ng Horizon ang "defaults" sa bawat environment.
     * @param array<string, array{0: mixed, 1: mixed}> $limits pool => [min, max] mula sa env
     * @param array<int, string> $others ang mga supervisor ng ibang Horizon (chatbot, chatblast)
     * @return array<string, array<string, array<string, mixed>>>
     */
    public static function environments(string $state, array $limits, array $others, int $sleep): array
    {
        if ($state === self::OFF) return [];

        $pools = array_fill_keys($others, ['maxProcesses' => 0]);
        foreach (self::POOLS as $name => $p) {
            [$min, $max] = self::limits($name, $limits[$name][0] ?? null, $limits[$name][1] ?? null);
            $pools[$name] = [
                'connection' => self::CONNECTION, 'queue' => [$p['queue']],
                // Isang queue sa pool: "auto" + "time" ay dumadagdag habang may naghihintay na job, kahit isa lang; fixed kapag min = max.
                'balance' => 'auto', 'autoScalingStrategy' => 'time', 'minProcesses' => $min, 'maxProcesses' => $max,
                'balanceMaxShift' => 2, 'balanceCooldown' => 1,
                'maxTime' => 3600, 'maxJobs' => 0, 'memory' => 256, 'tries' => $p['tries'], 'timeout' => $p['timeout'], 'nice' => 0, 'sleep' => $sleep,
            ];
        }

        return [self::ENVIRONMENT => $pools];
    }
}
