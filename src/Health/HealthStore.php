<?php

declare(strict_types=1);

namespace Aio\Health;

use PDO;

/**
 * Where results go (MS-OPS-05, MS-OPS-06, M-079): health_checks, and an alert
 * under rule MS-OPS-06 for each problem, closed again when the check clears.
 */
final class HealthStore
{
    public const RULE = 'MS-OPS-06';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string, array{state: string, message: string}> $results
     * @return array{opened: list<string>, closed: list<string>}
     */
    public function save(array $results, string $nowDb): array
    {
        $out = ['opened' => [], 'closed' => []];
        $rule = $this->pdo->prepare('SELECT id FROM alert_rules WHERE code = ?');
        $rule->execute([self::RULE]);
        $ruleId = (int) $rule->fetchColumn();
        $this->pdo->beginTransaction();
        try {
            foreach ($results as $name => $r) {
                $this->pdo->prepare(
                    'INSERT INTO health_checks (name, state, message, since, checked_at) VALUES (?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE since = IF(state = VALUES(state), since, VALUES(since)), state = VALUES(state),
                            message = VALUES(message), checked_at = VALUES(checked_at)'
                )->execute([$name, $r['state'], mb_substr($r['message'], 0, 500), $nowDb, $nowDb]);
                if ($ruleId === 0) {
                    continue;
                }
                $change = in_array($r['state'], ['warn', 'fail'], true)
                    ? $this->open($ruleId, $name, $r, $nowDb)
                    : $this->close($ruleId, $name, $nowDb);
                if ($change !== null) {
                    $out[$change][] = $name;
                }
            }
            // A check that no longer exists leaves no row behind.
            $in = implode(',', array_fill(0, count(HealthChecks::TITLES), '?'));
            $this->pdo->prepare("DELETE FROM health_checks WHERE name NOT IN ($in)")->execute(array_keys(HealthChecks::TITLES));
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return $out;
    }

    /** @return ?int the open alert's ID for a check */
    public function openAlert(string $check): ?int
    {
        $s = $this->pdo->prepare("SELECT a.id FROM alerts a JOIN alert_rules r ON r.id = a.rule_id WHERE r.code = ? AND a.finding_key = ? AND a.state <> 'closed'");
        $s->execute([self::RULE, 'health:' . $check]);
        $v = $s->fetchColumn();
        return $v === false ? null : (int) $v;
    }

    /** @param array{state: string, message: string} $r */
    private function open(int $ruleId, string $name, array $r, string $nowDb): ?string
    {
        $title = mb_substr((HealthChecks::TITLES[$name] ?? $name) . ': ' . $r['message'], 0, 500);
        $severity = $r['state'] === 'fail' ? 'high' : 'medium';
        $id = $this->openAlert($name);
        if ($id !== null) {
            $this->pdo->prepare('UPDATE alerts SET severity = ?, title = ?, last_seen = ? WHERE id = ?')->execute([$severity, $title, $nowDb, $id]);
            return null;
        }
        $this->pdo->prepare('INSERT INTO alerts (rule_id, host_pk, finding_key, severity, title, first_seen, last_seen) VALUES (?, NULL, ?, ?, ?, ?, ?)')
            ->execute([$ruleId, 'health:' . $name, $severity, $title, $nowDb, $nowDb]);
        return 'opened';
    }

    private function close(int $ruleId, string $name, string $nowDb): ?string
    {
        $s = $this->pdo->prepare("UPDATE alerts SET state = 'closed', closed_at = ?, close_note = 'The check cleared.' WHERE rule_id = ? AND finding_key = ? AND state <> 'closed'");
        $s->execute([$nowDb, $ruleId, 'health:' . $name]);
        return $s->rowCount() > 0 ? 'closed' : null;
    }
}
