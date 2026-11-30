<?php
/**
 * Health (MS-OPS-05, M-079): every check with its state, for any signed-in
 * user; no secrets. Written every minute by the health job.
 *
 * @var array<string, mixed> $v
 * @var callable(mixed): string $e
 */
$h = $v['health'];
$label = ['ok' => 'OK', 'warn' => 'Warning', 'fail' => 'Problem', 'na' => 'Not built'];
?>
<p class="crumbs small"><a href="/">Server map</a> › Health</p>
<h1>Health of the mothership</h1>
<?php if ($h['stale']) : ?>
<p class="notice bad" role="alert"><?= $e($h['last'] === null ? 'The health checks have not run yet.' : 'The health checks have not run since ' . substr($h['last'], 0, 19) . ' UTC, so what is shown here is old.') ?></p>
<?php endif; ?>
<section class="panel">
  <table class="grid">
    <thead><tr><th>Check</th><th>State</th><th>Details</th><th>In this state since (UTC)</th></tr></thead>
    <tbody>
    <?php foreach ($h['rows'] as $r) : ?>
      <tr>
        <td><?= $e($r['title']) ?></td>
        <td><span class="badge b-h-<?= $e($r['state']) ?>"><?= $e($label[$r['state']] ?? $r['state']) ?></span></td>
        <td><?= $e($r['message']) ?></td>
        <td class="nowrap"><?= $e(substr($r['since'], 0, 19)) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($h['rows'] === []) : ?><tr><td colspan="4" class="muted">No results yet.</td></tr><?php endif; ?>
    </tbody>
  </table>
  <p class="muted small">Checked every minute<?= $h['last'] === null ? '' : $e(', last at ' . substr($h['last'], 0, 19) . ' UTC') ?>. A problem also opens an alert, which closes when the check clears; the alerts page comes with milestone 7.</p>
</section>
