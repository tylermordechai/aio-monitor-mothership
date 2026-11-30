<?php

declare(strict_types=1);

namespace Aio\Tests\Unit;

use Aio\Jobs\PartitionPlan;
use PHPUnit\Framework\TestCase;

/** MS-DAT-02: which partitions to make and which have expired (M-076). */
final class PartitionPlanTest extends TestCase
{
    private const FRESH = [['name' => 'p_start', 'bound' => '2026-11-01'], ['name' => 'p_future', 'bound' => null]];

    /** @return list<array{name: string, bound: ?string}> */
    private static function after(string $today): array
    {
        return array_merge([self::FRESH[0]], PartitionPlan::toCreate(self::FRESH, 'day', $today, 7), [self::FRESH[1]]);
    }

    public function testBounds(): void
    {
        self::assertSame('2026-11-01', PartitionPlan::bound("'2026-11-01 00:00:00'"));
        self::assertSame('2026-11-01', PartitionPlan::bound("'2026-11-01'"));
        self::assertNull(PartitionPlan::bound('MAXVALUE'));
        $this->expectException(\RuntimeException::class);
        PartitionPlan::bound("'2026-11-01 12:00:00'");
    }

    public function testFirstRunCoversEveryDayToSevenAhead_MS_DAT_02(): void
    {
        $new = PartitionPlan::toCreate(self::FRESH, 'day', '2026-11-30', 7);
        self::assertSame(['name' => 'p20261101', 'bound' => '2026-11-02'], $new[0]);
        self::assertSame(['name' => 'p20261207', 'bound' => '2026-12-08'], $new[count($new) - 1]);
        self::assertCount(37, $new);
    }

    public function testNextNightAddsOneAndARerunNothing_MS_DAT_02(): void
    {
        $have = self::after('2026-11-30');
        self::assertSame([], PartitionPlan::toCreate($have, 'day', '2026-11-30', 7));
        self::assertSame(7, PartitionPlan::ahead($have, 'day', '2026-11-30'));
        self::assertSame(6, PartitionPlan::ahead($have, 'day', '2026-12-01'));
        self::assertSame(0, PartitionPlan::ahead($have, 'day', '2026-12-20'));
        self::assertSame([['name' => 'p20261208', 'bound' => '2026-12-09']], PartitionPlan::toCreate($have, 'day', '2026-12-01', 7));
        // After two weeks without a run, every missed day gets its partition.
        self::assertCount(20, PartitionPlan::toCreate($have, 'day', '2026-12-20', 7));
    }

    public function testMonthsAcrossAYearEnd(): void
    {
        $new = PartitionPlan::toCreate(self::FRESH, 'month', '2026-11-30', 2);
        self::assertSame([
            ['name' => 'p202611', 'bound' => '2026-12-01'],
            ['name' => 'p202612', 'bound' => '2027-01-01'],
            ['name' => 'p202701', 'bound' => '2027-02-01'],
        ], $new);
        $have = array_merge([self::FRESH[0]], $new, [self::FRESH[1]]);
        self::assertSame(2, PartitionPlan::ahead($have, 'month', '2026-11-30'));
        self::assertSame(1, PartitionPlan::ahead($have, 'month', '2026-12-31'));
    }

    public function testALongStoppedServerGetsAboutAHundredDaysNotThousands(): void
    {
        $new = PartitionPlan::toCreate(self::FRESH, 'day', '2028-06-01', 7);
        self::assertSame(['name' => 'p20280226', 'bound' => '2028-02-27'], $new[0], 'everything older shares one');
        self::assertSame(['name' => 'p20280227', 'bound' => '2028-02-28'], $new[1]);
        self::assertSame(['name' => 'p20280608', 'bound' => '2028-06-09'], $new[count($new) - 1]);
        self::assertCount(104, $new);
        self::assertSame('p202604', PartitionPlan::toCreate([['name' => 'p_start', 'bound' => '2020-01-01'], self::FRESH[1]], 'month', '2028-07-15', 2)[0]['name']);
    }

    public function testNoFuturePartitionStops(): void
    {
        $this->expectExceptionMessage('p_future');
        PartitionPlan::toCreate([self::FRESH[0]], 'day', '2026-11-30', 7);
    }

    public function testExpiredOnlyWhenEveryRowIsOldEnough_MS_DAT_02(): void
    {
        $have = self::after('2026-11-30');
        // 30 November minus 5 days: 25 November is the first day kept.
        $x = PartitionPlan::expired($have, '2026-11-30', 5);
        self::assertSame(['name' => 'p_start', 'lower' => null, 'bound' => '2026-11-01'], $x[0]);
        self::assertSame(['name' => 'p20261124', 'lower' => '2026-11-24', 'bound' => '2026-11-25'], $x[count($x) - 1]);
        self::assertCount(25, $x);
        self::assertSame([], PartitionPlan::expired($have, '2026-11-30', 90));
        // However far the clock runs, p_future stays.
        self::assertNotContains('p_future', array_column(PartitionPlan::expired($have, '2030-01-01', 1), 'name'));
    }

    public function testKeepDaysBelowOneIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PartitionPlan::expired(self::FRESH, '2026-11-30', 0);
    }
}
