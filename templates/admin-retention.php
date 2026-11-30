<?php
/**
 * How long each table is kept (admins, read only; MS-DAT-02, MS-SEC-07,
 * M-078). Changed with bin/retention.php on the server, which audits it.
 *
 * @var array<string, mixed> $v
 * @var callable(mixed): string $e
 */
$how = ['drop_partition' => 'dropped by the ', 'delete_rows' => 'rows deleted', 'none' => 'kept'];
?>
<p class="crumbs small"><a href="/">Server map</a> › Retention</p>
<h1>Retention</h1>
<section class="panel">
  <p class="muted small">The nightly job removes what is older. Detail is removed only after its daily summary is built. To change a period, on the server: <code>sudo php bin/retention.php set &lt;table&gt; &lt;days&gt;</code> (audited). The audit log is never kept less than 2 years, and command lines never more than 30 days.</p>
  <table class="grid">
    <thead><tr><th>Table</th><th>Kept (days)</th><th>How</th><th>Dropped before</th><th>Note</th></tr></thead>
    <tbody>
    <?php foreach ($v['policies'] as $t => $p) : ?>
      <tr>
        <td><?= $e($t) ?></td>
        <td><?= $e($p['keep_days']) ?></td>
        <td><?= $e(($how[$p['method']] ?? $p['method']) . ($p['method'] === 'drop_partition' ? $p['unit'] : '')) ?></td>
        <td class="nowrap"><?= $e($v['keptFrom'][$t] ?? '-') ?></td>
        <td><?= $e($p['note']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<section class="panel">
  <h2>Latest nightly runs</h2>
  <table class="grid">
    <thead><tr><th>Job</th><th>Started (UTC)</th><th>Finished (UTC)</th><th>Result</th></tr></thead>
    <tbody>
    <?php foreach ($v['runs'] as $r) : ?>
      <tr>
        <td><?= $e($r['job']) ?></td>
        <td class="nowrap"><?= $e(substr((string) $r['started_at'], 0, 19)) ?></td>
        <td class="nowrap"><?= $e(substr((string) ($r['finished_at'] ?? '-'), 0, 19)) ?></td>
        <td><?= $e($r['status']) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($v['runs'] === []) : ?><tr><td colspan="4" class="muted">No runs yet.</td></tr><?php endif; ?>
    </tbody>
  </table>
</section>
