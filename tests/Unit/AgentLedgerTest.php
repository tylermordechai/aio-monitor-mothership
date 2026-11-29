<?php

declare(strict_types=1);

namespace Aio\Tests\Unit;

use Aio\Ingest\AgentLedger;
use PHPUnit\Framework\TestCase;

/** M-072: the real-agent "0 lost" check (MS-ING-04). */
final class AgentLedgerTest extends TestCase
{
    private static function bitmap(int $max, array $seqs): string
    {
        $b = str_repeat("\0", intdiv($max, 8) + 1);
        foreach ($seqs as $s) {
            AgentLedger::mark($b, $s);
        }
        return $b;
    }

    public function testEverySeqHeld_MS_ING_04(): void
    {
        $max = 5851;
        $g = AgentLedger::gaps(self::bitmap($max, range(1, $max)), $max);
        self::assertSame(['held' => $max, 'missing' => 0, 'ranges' => []], $g);
    }

    public function testGapsAreListedAsRanges_MS_ING_04(): void
    {
        $max = 40;
        $held = array_diff(range(1, $max), [1, 8, 9, 10, 16, 17, 33, 40]);
        $g = AgentLedger::gaps(self::bitmap($max, $held), $max);
        self::assertSame(8, $g['missing']);
        self::assertSame(32, $g['held']);
        self::assertSame([[1, 1], [8, 10], [16, 17], [33, 33], [40, 40]], $g['ranges']);
        self::assertSame('1, 8-10, 16-17, 33, 40', AgentLedger::rangeText($g['ranges']));
    }

    public function testRangeLimitAndOutOfRangeSeqsIgnored(): void
    {
        $max = 100;
        // Every odd seq held; seqs 0, -3 and 101+ must not break anything.
        $b = self::bitmap($max, array_merge(range(1, $max, 2), [0, -3, 101, 5000]));
        $g = AgentLedger::gaps($b, $max, 5);
        self::assertSame(50, $g['missing']);
        self::assertCount(5, $g['ranges']);
        self::assertSame([2, 2], $g['ranges'][0]);
    }

    public function testNothingHeld(): void
    {
        $g = AgentLedger::gaps(self::bitmap(3, []), 3);
        self::assertSame(['held' => 0, 'missing' => 3, 'ranges' => [[1, 3]]], $g);
    }

    public function testTablesReadNeverIncludeCommandLines_MS_SEC_07(): void
    {
        $t = AgentLedger::seqTables();
        self::assertArrayNotHasKey('process_command_lines', $t);
        self::assertArrayNotHasKey('executables', $t, 'its rows may belong to another agent (M-073)');
        self::assertSame(['seq'], $t['executable_sightings']);
        self::assertSame(['first_seq', 'last_seq'], $t['coverage_gaps']);
        self::assertSame(['seq'], $t['net_flows']);
        self::assertSame(['seq'], $t['quarantine']);
        self::assertArrayHasKey('process_events', $t);
    }
}
