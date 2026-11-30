<?php

declare(strict_types=1);

namespace Aio\Health;

use PDO;

/** What the dashboard shows of the health checks (MS-OPS-05, M-079). Read as aio_dashboard. */
final class HealthView
{
    public function __construct(private readonly PDO $pdo, private readonly int $staleAfterS)
    {
    }

    /**
     * @return array{rows: list<array{name: string, title: string, state: string, message: string, since: string, checked_at: string}>,
     *               stale: bool, last: ?string, problems: int, worst: string}
     *   worst: ok, warn or fail; results that are too old count as fail
     */
    public function load(int $now): array
    {
        $by = [];
        foreach ($this->pdo->query('SELECT name, state, message, since, checked_at FROM health_checks')->fetchAll() as $r) {
            $by[(string) $r['name']] = $r;
        }
        $rows = [];
        $last = null;
        $problems = 0;
        $worst = 'ok';
        foreach (HealthChecks::TITLES as $name => $title) {
            if (!isset($by[$name])) {
                continue;
            }
            $r = $by[$name];
            $rows[] = ['name' => $name, 'title' => $title, 'state' => (string) $r['state'], 'message' => (string) $r['message'], 'since' => (string) $r['since'], 'checked_at' => (string) $r['checked_at']];
            $last = max((string) $last, (string) $r['checked_at']);
            if ($r['state'] === 'fail' || $r['state'] === 'warn') {
                $problems++;
                $worst = $r['state'] === 'fail' || $worst === 'fail' ? 'fail' : 'warn';
            }
        }
        $stale = $last === null || $last === '' || strtotime($last . ' UTC') < $now - $this->staleAfterS;
        return ['rows' => $rows, 'stale' => $stale, 'last' => $last === '' ? null : $last, 'problems' => $problems, 'worst' => $stale ? 'fail' : $worst];
    }
}
