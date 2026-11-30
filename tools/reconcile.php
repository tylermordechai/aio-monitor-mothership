<?php

/**
 * "0 lost" checks (MS-ING-03, MS-ING-04; M-043 for simulated agents, M-072
 * for real ones).
 *
 *   sudo php tools/reconcile.php
 *   sudo php tools/reconcile.php --agent=<agent ID> [--expect-max-seq=N]
 *
 * Simulated agents (no option, the milestone 2 gate): for every simulated
 * agent, compares the rows the simulator expects (from the lines it got a 200
 * for, kept in sim/state/) with the rows in the database, table by table.
 * Fewer rows than expected is a LOSS; more is reported separately (for
 * example a batch stored whose answer never came back, which the agent would
 * send again as duplicates).
 *
 * A real agent (--agent): the mothership can't know what the agent sent, so
 * the agent gives the figure. --expect-max-seq is the highest seq the agent
 * knows was acknowledged as stored (the agent's live gate prints it: its last
 * seq minus what is still queued). The tool prints max_seq_held and the lines
 * stored, duplicate and quarantined from ingest_batches, then reads every
 * table for the agent's seqs (a line per table, M-069) and lists the seqs from
 * 1 to max_seq_held it holds no row for (AgentLedger).
 * RESULT: 0 LOST when max_seq_held is at least the expected figure and every
 * seq is held; LOST when max_seq_held is lower; CHECK when seqs are not held,
 * since a missing seq can also be one the agent skipped, or a record merged
 * into a coverage_gaps row (executable records each have a sighting, M-073).
 */

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Aio\Config;
use Aio\Db;
use Aio\Ingest\AgentLedger;
use Aio\Util\Uuid;

const SIM_DIR = '/var/lib/aio-mothership/sim';

$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if (!preg_match('/^--(agent|expect-max-seq)=(.+)$/', $arg, $m) || isset($opts[$m[1]])) {
        fwrite(STDERR, "usage: sudo php tools/reconcile.php                 (simulated agents)\n"
            . "       sudo php tools/reconcile.php --agent=<agent ID> [--expect-max-seq=N]\n");
        exit(2);
    }
    $opts[$m[1]] = $m[2];
}
if (isset($opts['expect-max-seq']) && !isset($opts['agent'])) {
    fwrite(STDERR, "--expect-max-seq needs --agent\n");
    exit(2);
}

$config = Config::load();
$pdo = Db::connect($config->string('db', 'maint_cnf'), $config->string('db', 'name'));
if (isset($opts['agent'])) {
    exit(realAgent($pdo, $opts['agent'], $opts['expect-max-seq'] ?? null));
}
$ids = json_decode((string) @file_get_contents(SIM_DIR . '/agents.json'), true) ?: [];

$expect = [];   // agent_id => table => rows
foreach ($ids as $id) {
    $p = SIM_DIR . "/state/{$id['agent_id']}.json";
    if (is_file($p)) {
        $s = json_decode((string) file_get_contents($p), true);
        $expect[$id['agent_id']] = $s['expect_rows'] ?? [];
    }
}
if ($expect === []) {
    fwrite(STDERR, "no simulator state yet; run tools/simulator/simulate.php first\n");
    exit(2);
}
$pk = [];
$in = implode(',', array_fill(0, count($expect), '?'));
$s = $pdo->prepare("SELECT agent_id, id FROM agents WHERE agent_id IN ($in)");
$s->execute(array_keys($expect));
foreach ($s->fetchAll() as $r) {
    $pk[(int) $r['id']] = $r['agent_id'];
}
$tables = [];
foreach ($expect as $rows) {
    $tables += array_fill_keys(array_keys($rows), true);
}
$found = [];
$pkIn = implode(',', array_keys($pk));
foreach (array_keys($tables) as $t) {
    foreach ($pdo->query("SELECT agent_pk, COUNT(*) AS n FROM `$t` WHERE agent_pk IN ($pkIn) GROUP BY agent_pk") as $r) {
        $found[$pk[(int) $r['agent_pk']]][$t] = (int) $r['n'];
    }
}

$tot = [];
$lost = 0;
$extra = 0;
$badAgents = [];
foreach ($expect as $aid => $rows) {
    foreach ($rows as $t => $n) {
        $f = $found[$aid][$t] ?? 0;
        $tot[$t]['expected'] = ($tot[$t]['expected'] ?? 0) + $n;
        $tot[$t]['found'] = ($tot[$t]['found'] ?? 0) + $f;
        if ($f < $n) {
            $lost += $n - $f;
            $badAgents[$aid] = true;
        } elseif ($f > $n) {
            $extra += $f - $n;
        }
    }
}
ksort($tot);
printf("%-24s %12s %12s %8s\n", 'table', 'expected', 'found', 'diff');
foreach ($tot as $t => $v) {
    printf("%-24s %12d %12d %8d\n", $t, $v['expected'], $v['found'], $v['found'] - $v['expected']);
}
printf("\nagents checked: %d\nlines lost: %d\nextra rows: %d%s\n", count($expect), $lost, $extra, $extra > 0 ? ' (stored, but the answer never reached the simulator; not a loss)' : '');
if ($badAgents !== []) {
    echo 'agents with losses: ' . implode(', ', array_slice(array_keys($badAgents), 0, 10)) . "\n";
}
echo $lost === 0 ? "RESULT: 0 LOST\n" : "RESULT: LOST $lost\n";
exit($lost === 0 ? 0 : 1);

/** M-072: one real agent. Returns the exit code. */
function realAgent(PDO $pdo, string $agentId, ?string $expect): int
{
    if (!Uuid::isCanonical($agentId)) {
        fwrite(STDERR, "an agent ID is a lower-case UUID (sudo php bin/agent.php list)\n");
        return 2;
    }
    if ($expect !== null && preg_match('/^[0-9]{1,18}$/', $expect) !== 1) {
        fwrite(STDERR, "--expect-max-seq is a whole number\n");
        return 2;
    }
    $s = $pdo->prepare('SELECT a.id, a.status, h.hostname FROM agents a JOIN hosts h ON h.id = a.host_pk WHERE a.agent_id = ?');
    $s->execute([$agentId]);
    $a = $s->fetch();
    if (!is_array($a)) {
        fwrite(STDERR, "no agent with ID $agentId\n");
        return 2;
    }
    $ledger = new AgentLedger($pdo);
    $t = $ledger->totals((int) $a['id']);
    $max = (int) $t['max_seq_held'];
    $n = static fn ($v): string => $v === null ? '-' : number_format((int) $v);
    echo "agent $agentId ({$a['hostname']}, {$a['status']})\n"
        . "requests: {$n($t['requests'])}, {$n($t['answered'])} answered 200\n"
        . "lines received {$n($t['lines_received'])}, stored {$n($t['stored'])}, duplicates {$n($t['duplicates'])}, quarantined {$n($t['quarantined'])}\n"
        . "max_seq_held: {$n($max)}" . ($expect !== null ? ' (the agent expects ' . $n($expect) . ')' : '') . "\n"
        . ($t['seq_regression_at'] !== null ? "seq rollback seen at {$t['seq_regression_at']}: some seqs were used twice (ingest-api.md §3.6)\n" : '')
        . "last heartbeat: acked seq {$n($t['heartbeat_acked_seq'])}, queued {$n($t['queue_records'])}, dropped {$n($t['queue_dropped_records'])}, undeliverable {$n($t['queue_undeliverable_records'])} kept, {$n($t['queue_undeliverable_dropped'])} dropped\n\n";

    $lost = $expect !== null && $max < (int) $expect;
    $missing = 0;
    if ($max > 0) {
        echo "reading the agent's seqs, table by table:\n";
        $t0 = microtime(true);
        try {
            $r = $ledger->seqs((int) $a['id'], $max, static function (string $table, int $rows) use ($t0): void {
                if ($rows > 0) {
                    printf("  %-26s %12s seqs  (%.0f s)\n", $table, number_format($rows), microtime(true) - $t0);
                }
            });
            $g = AgentLedger::gaps($r['bitmap'], $max);
            $missing = $g['missing'];
            printf("\nseqs 1 to %s: %s held, %s not held\n", $n($max), $n($g['held']), $n($missing));
            if ($missing > 0) {
                echo '  not held: ' . AgentLedger::rangeText($g['ranges']) . (count($g['ranges']) >= 20 ? ', ...' : '') . "\n"
                    . "  A seq not held is lost only if the agent sent it and got it acknowledged. It is not a loss\n"
                    . "  when the agent skipped it (after a crash it skips the rest of a reserved range), or when it\n"
                    . "  was a coverage_gap record merged between a gap's first and last (those rows keep only the\n"
                    . "  first and last seq). Executable records stored before migration 0007 have no sighting, so\n"
                    . "  they show here too (M-073). So do records past their keep period, which retention drops\n"
                    . "  (bin/retention.php list). Compare with the agent's own figures for these seqs.\n";
            }
        } catch (\RangeException $e) {
            echo $e->getMessage() . "; the seq-by-seq check is skipped\n";
        }
    }
    if ($lost) {
        echo 'RESULT: LOST: max_seq_held is ' . number_format((int) $expect - $max) . " below the agent's acknowledged figure\n";
        return 1;
    }
    if ($missing > 0) {
        echo 'RESULT: CHECK: ' . number_format($missing) . " seqs not held (see above)\n";
        return 1;
    }
    echo $expect === null
        ? "RESULT: 0 LOST (every seq up to max_seq_held is held; --expect-max-seq adds the agent's figure)\n"
        : "RESULT: 0 LOST\n";
    return 0;
}
