<?php

declare(strict_types=1);

namespace Aio\Jobs;

use Aio\Util\Time;
use PDO;

/** One row in job_runs per run of a background job (MS-OPS-05). Details never hold a secret (MS-SEC-10). */
final class JobRun
{
    private function __construct(private readonly PDO $pdo, private readonly int $id)
    {
    }

    /** Starts a run. A run of this job left "running" (a crash, a reboot) is closed as failed. */
    public static function start(PDO $pdo, string $job): self
    {
        $pdo->prepare("UPDATE job_runs SET status = 'failed', finished_at = ?, details = ? WHERE job = ? AND status = 'running'")
            ->execute([Time::nowDb(), '{"error":"did not finish (stopped or crashed)"}', $job]);
        $pdo->prepare("INSERT INTO job_runs (job, started_at, status) VALUES (?, ?, 'running')")->execute([$job, Time::nowDb()]);
        return new self($pdo, (int) $pdo->lastInsertId());
    }

    /** @param array<string, mixed> $details */
    public function finish(bool $ok, array $details): void
    {
        $this->pdo->prepare('UPDATE job_runs SET finished_at = ?, status = ?, details = ? WHERE id = ?')->execute([
            Time::nowDb(),
            $ok ? 'ok' : 'failed',
            json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            $this->id,
        ]);
    }
}
