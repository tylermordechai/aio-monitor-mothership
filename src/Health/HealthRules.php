<?php

declare(strict_types=1);

namespace Aio\Health;

/**
 * Every health check's verdict from what was measured (MS-OPS-05, M-079).
 * Pure, so each one is unit tested firing and clearing. Thresholds come from
 * the [health] settings, all (confirm) (M-075). A message never holds a
 * secret, and only says what a signed-in viewer may know.
 *
 * States: ok, warn, fail, and na (the thing isn't built yet).
 */
final class HealthRules
{
    /** @return array{state: string, message: string} */
    public static function disk(?float $freePercent, float $warnBelow, float $failBelow): array
    {
        if ($freePercent === null) {
            return self::r('fail', "The disk's free space could not be read.");
        }
        $m = sprintf('%.0f %% of the database disk is free.', $freePercent);
        return match (true) {
            $freePercent < $failBelow => self::r('fail', $m . sprintf(' Below %.0f %%: ingest refuses data when it is full.', $failBelow)),
            $freePercent < $warnBelow => self::r('warn', $m . sprintf(' Below %.0f %%.', $warnBelow)),
            default => self::r('ok', $m),
        };
    }

    /** @return array{state: string, message: string} */
    public static function database(?string $error): array
    {
        return $error === null ? self::r('ok', 'The database answers.') : self::r('fail', 'The database does not answer the health job.');
    }

    /**
     * Agents that check in but send nothing.
     *
     * @return array{state: string, message: string}
     */
    public static function ingestRate(int $agentsCheckingIn, int $batchesStored, int $quietS): array
    {
        $min = (int) round($quietS / 60);
        if ($agentsCheckingIn > 0 && $batchesStored === 0) {
            return self::r('fail', "$agentsCheckingIn agents have been checking in, but no batch was stored in the last $min minutes.");
        }
        return self::r('ok', $agentsCheckingIn === 0 ? 'No agent has been checking in lately, so no data is expected.' : "$batchesStored batches stored in the last $min minutes.");
    }

    /** @return array{state: string, message: string} */
    public static function ingestErrors(int $requests, int $notOk, float $warnPercent, int $minRequests): array
    {
        if ($requests === 0) {
            return self::r('ok', 'No ingest requests in the window.');
        }
        $p = 100 * $notOk / $requests;
        $m = sprintf('%d of %d ingest requests were not answered 200 (%.1f %%).', $notOk, $requests, $p);
        return self::r($requests >= $minRequests && $p > $warnPercent ? 'warn' : 'ok', $m);
    }

    /** @return array{state: string, message: string} */
    public static function quarantine(int $rows, int $windowS): array
    {
        $h = $windowS >= 7200 ? sprintf('%d hours', round($windowS / 3600)) : sprintf('%d seconds', $windowS);
        return $rows > 0 ? self::r('warn', "$rows lines were quarantined in the last $h.") : self::r('ok', "No line was quarantined in the last $h.");
    }

    /**
     * A background job: its last run failed, or its last success is too old.
     *
     * @return array{state: string, message: string}
     */
    public static function job(string $what, ?string $lastStatus, ?int $lastOkAgeS, int $maxAgeS): array
    {
        if ($lastOkAgeS === null) {
            return self::r('fail', "$what has never finished successfully.");
        }
        $m = "$what last succeeded " . self::age($lastOkAgeS) . ' ago.';
        if ($lastStatus === 'failed') {
            return self::r('fail', $m . ' Its last run FAILED.');
        }
        return $lastOkAgeS > $maxAgeS ? self::r('fail', $m . ' Expected within ' . self::age($maxAgeS) . '.') : self::r('ok', $m);
    }

    /**
     * @param array<string, array{unit: string, ahead: int}> $ahead per table
     * @return array{state: string, message: string}
     */
    public static function partitionsAhead(array $ahead, int $warnBelow, int $failBelow, int $monthsWarnBelow): array
    {
        if ($ahead === []) {
            return self::r('fail', 'No partitioned tables were found.');
        }
        $days = array_map(static fn (array $a): int => $a['ahead'], array_filter($ahead, static fn (array $a): bool => $a['unit'] === 'day'));
        $months = array_map(static fn (array $a): int => $a['ahead'], array_filter($ahead, static fn (array $a): bool => $a['unit'] === 'month'));
        $d = $days === [] ? $warnBelow : min($days);
        $m = $months === [] ? $monthsWarnBelow : min($months);
        $which = $days === [] ? '' : ' (' . array_search($d, $days, true) . ')';
        $msg = "Partitions reach at least $d days" . ($months === [] ? '' : " and $m months") . ' ahead in every table' . ($d < $warnBelow ? "; fewest$which." : '.');
        return self::r(match (true) {
            $d < $failBelow || $m < 1 => 'fail',
            $d < $warnBelow || $m < $monthsWarnBelow => 'warn',
            default => 'ok',
        }, $msg);
    }

    /**
     * @param array<string, ?int> $expires name => expiry (epoch), null when it can't be read
     * @return array{state: string, message: string}
     */
    public static function certificates(array $expires, int $now, int $warnDays): array
    {
        $bad = [];
        $state = 'ok';
        foreach ($expires as $name => $at) {
            if ($at === null) {
                $state = 'fail';
                $bad[] = "$name can't be read";
            } elseif ($at <= $now) {
                $state = 'fail';
                $bad[] = "$name has EXPIRED";
            } elseif ($at - $now < $warnDays * 86_400) {
                $state = $state === 'fail' ? 'fail' : 'warn';
                $bad[] = sprintf('%s expires on %s', $name, gmdate('Y-m-d', $at));
            }
        }
        return self::r($state, $bad === [] ? "No certificate expires within $warnDays days." : ucfirst(implode('; ', $bad)) . '.');
    }

    /** @return array{state: string, message: string} */
    public static function crl(string $state, string $message): array
    {
        return self::r(['ok' => 'ok', 'warn' => 'warn'][$state] ?? 'fail', $message);
    }

    /** @return array{state: string, message: string} */
    public static function reboot(bool $pending): array
    {
        return $pending ? self::r('warn', 'An update needs a reboot of the server.') : self::r('ok', 'No reboot is pending.');
    }

    private static function age(int $s): string
    {
        return match (true) {
            $s < 120 => "$s seconds",
            $s < 7200 => round($s / 60) . ' minutes',
            $s < 172_800 => round($s / 3600) . ' hours',
            default => round($s / 86_400) . ' days',
        };
    }

    /** @return array{state: string, message: string} */
    private static function r(string $state, string $message): array
    {
        return ['state' => $state, 'message' => $message];
    }
}
