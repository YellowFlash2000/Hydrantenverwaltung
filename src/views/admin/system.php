<?php
/** @var array $sections */
/** @var array $summary */
$marks = ['ok' => '✔', 'warn' => '!', 'bad' => '✘', 'info' => 'i'];
$names = ['ok' => 'in Ordnung', 'warn' => 'Hinweis', 'bad' => 'Fehler', 'info' => 'Information'];
?>
<div class="card-head">
  <h1>System</h1>
</div>
<p class="hint">Diese Seite prüft den Webspace im laufenden Betrieb, so wie der Einrichtungsdialog es bei der Einrichtung getan hat. Sie zeigt keine Zugangsdaten und keine Schlüssel.</p>

<?php if ($summary['bad'] > 0): ?>
  <div class="alert alert-error" role="alert"><?= (int) $summary['bad'] ?> Prüfung<?= $summary['bad'] === 1 ? '' : 'en' ?> mit Fehler<?= $summary['warn'] > 0 ? ', ' . (int) $summary['warn'] . ' mit Hinweis' : '' ?>.</div>
<?php elseif ($summary['warn'] > 0): ?>
  <div class="alert alert-warning"><?= (int) $summary['warn'] ?> Hinweis<?= $summary['warn'] === 1 ? '' : 'e' ?>, keine Fehler.</div>
<?php else: ?>
  <div class="alert alert-success">Alle Prüfungen sind in Ordnung.</div>
<?php endif; ?>

<?php foreach ($sections as $s): ?>
  <section class="card">
    <h2><?= e($s['title']) ?></h2>
    <ul class="checklist">
      <?php foreach ($s['rows'] as $r): ?>
        <li class="<?= e($r['status']) ?>">
          <span class="mark" aria-hidden="true"><?= e($marks[$r['status']] ?? '') ?></span>
          <span class="check-text">
            <span class="sr-only"><?= e($names[$r['status']] ?? '') ?>: </span><?= e($r['label']) ?>
            <?php if ($r['note'] !== ''): ?><span class="hint"> – <?= e($r['note']) ?></span><?php endif; ?>
          </span>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
<?php endforeach; ?>
