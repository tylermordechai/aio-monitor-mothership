<?php

declare(strict_types=1);

namespace Aio\Jobs;

use PDO;

/**
 * The partitions as they are in the database, and the retention policies
 * (MS-DAT-02, M-076). A table name is used in a statement only when it is in
 * information_schema's list of partitioned tables.
 */
final class PartitionStore
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array<string, array{keep_days: int, method: string, unit: string, note: ?string}> by table */
    public function policies(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT table_name, keep_days, method, partition_unit, note FROM retention_policies ORDER BY table_name')->fetchAll() as $r) {
            $out[(string) $r['table_name']] = [
                'keep_days' => (int) $r['keep_days'],
                'method' => (string) $r['method'],
                'unit' => (string) ($r['partition_unit'] ?? 'day'),
                'note' => $r['note'],
            ];
        }
        return $out;
    }

    /**
     * Every partitioned table of this database.
     *
     * @return array<string, array{column: string, type: string, partitions: list<array{name: string, bound: ?string}>}>
     */
    public function tables(): array
    {
        $out = [];
        $rows = $this->pdo->query(
            'SELECT TABLE_NAME AS t, PARTITION_NAME AS n, PARTITION_DESCRIPTION AS d, PARTITION_EXPRESSION AS x
               FROM information_schema.PARTITIONS
              WHERE TABLE_SCHEMA = DATABASE() AND PARTITION_NAME IS NOT NULL
              ORDER BY TABLE_NAME, PARTITION_ORDINAL_POSITION'
        )->fetchAll();
        foreach ($rows as $r) {
            $t = (string) $r['t'];
            $out[$t] ??= ['column' => trim((string) $r['x'], '` '), 'type' => 'datetime', 'partitions' => []];
            $out[$t]['partitions'][] = ['name' => (string) $r['n'], 'bound' => PartitionPlan::bound((string) $r['d'])];
        }
        $types = $this->pdo->query(
            "SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE = 'date'"
        )->fetchAll();
        foreach ($types as $r) {
            if (isset($out[(string) $r['t']]) && $out[(string) $r['t']]['column'] === (string) $r['c']) {
                $out[(string) $r['t']]['type'] = 'date';
            }
        }
        return $out;
    }

    /**
     * Splits p_future. Rows already in it move to the new partitions, so a
     * p_future with data takes a copy of those rows.
     *
     * @param list<array{name: string, bound: string}> $new
     */
    public function split(string $table, string $type, array $new): void
    {
        $parts = [];
        foreach ($new as $p) {
            $parts[] = "PARTITION `{$p['name']}` VALUES LESS THAN ('" . $p['bound'] . ($type === 'date' ? '' : ' 00:00:00') . "')";
        }
        $parts[] = 'PARTITION `' . PartitionPlan::FUTURE . '` VALUES LESS THAN (MAXVALUE)';
        $this->pdo->exec("ALTER TABLE `$table` REORGANIZE PARTITION `" . PartitionPlan::FUTURE . '` INTO (' . implode(', ', $parts) . ')');
    }

    public function drop(string $table, string $partition): void
    {
        $this->pdo->exec("ALTER TABLE `$table` DROP PARTITION `$partition`");
    }

    /**
     * An ALTER waits for the queries running on its table, and new ones
     * (ingest among them) queue behind it. So it gives up after a while and
     * the next night tries again.
     */
    public function shortLockWait(int $seconds = 30): void
    {
        $this->pdo->exec('SET SESSION lock_wait_timeout = ' . max(1, $seconds));
    }
}
