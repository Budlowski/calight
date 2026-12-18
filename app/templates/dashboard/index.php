<?php
// Persönliches Dashboard für den Arbeitsbeginn. Alle Daten stammen aus DashboardService
// (Rechte, Modulschalter und Sichtbarkeit serverseitig geprüft); das Template formatiert nur.
$title = 'Übersicht';
$contentClass = 'content-wide';
$data = is_array($dashboard ?? null) ? $dashboard : null;
$now = new DateTimeImmutable();
$hour = (int) $now->format('G');
$greeting = $hour < 11 ? 'Guten Morgen' : ($hour < 18 ? 'Guten Tag' : 'Guten Abend');
$weekdays = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];
$months = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
$firstName = trim(explode(' ', trim((string) ($currentUser['displayName'] ?? '')))[0] ?? '');
$money = static function (?string $value): string {
    if ($value === null || $value === '') return '';
    $negative = str_starts_with($value, '-');
    [$whole, $fraction] = array_pad(explode('.', ltrim($value, '+-'), 2), 2, '');
    $whole = preg_replace('/(?<=\d)(?=(?:\d{3})+$)/', '.', $whole) ?? $whole;
    return ($negative ? '−' : '') . $whole . ',' . str_pad(substr($fraction, 0, 2), 2, '0') . ' €';
};
$hours = static fn (int $minutes): string => number_format($minutes / 60, 1, ',', '.') . ' h';
$germanDate = static fn (?string $date): string => $date !== null && strlen($date) >= 10 ? substr($date, 8, 2) . '.' . substr($date, 5, 2) . '.' : '';
$relative = static function (string $timestamp) use ($now): string {
    try { $time = new DateTimeImmutable($timestamp); } catch (Throwable) { return ''; }
    $seconds = $now->getTimestamp() - $time->getTimestamp();
    if ($seconds >= 0 && $seconds < 3600) return 'vor ' . max(1, intdiv($seconds, 60)) . ' Min.';
    if ($time->format('Y-m-d') === $now->format('Y-m-d')) return 'heute, ' . $time->format('H:i');
    if ($time->format('Y-m-d') === $now->modify('-1 day')->format('Y-m-d')) return 'gestern, ' . $time->format('H:i');
    return $time->format('d.m.Y');
};
$icon = static fn (string $name, string $class = ''): string => '<span class="' . trim('dash-icon ' . $class) . '" data-icon="' . htmlspecialchars($name, ENT_QUOTES) . '" aria-hidden="true"></span>';
$dateText = $weekdays[(int) $now->format('w')] . ', ' . $now->format('j') . '. ' . $months[(int) $now->format('n') - 1] . ' ' . $now->format('Y');
?>
<div class="dash">
  <header class="dash-hero">
    <div class="dash-hero-text">
      <p class="dash-eyebrow"><?= $escape($dateText) ?> · KW <?= $escape($now->format('W')) ?></p>
      <h1><?= $escape($greeting . ($firstName !== '' ? ', ' . $firstName : '')) ?></h1>
      <?php if (($data['summary'] ?? '') !== ''): ?><p class="dash-summary"><?= $escape($data['summary']) ?></p><?php endif; ?>
      <?php if (($data['quickActions'] ?? []) !== []): ?>
      <nav class="dash-actions" aria-label="Schnellaktionen">
        <?php foreach ($data['quickActions'] as $action): ?>
        <a class="dash-action" href="<?= $escape($action['url']) ?>"><?= $icon($action['icon']) ?><span><?= $escape($action['label']) ?></span></a>
        <?php endforeach; ?>
      </nav>
      <?php endif; ?>
    </div>
    <div class="dash-sheet" aria-hidden="true">
      <span class="dash-sheet-month"><?= $escape($months[(int) $now->format('n') - 1]) ?></span>
      <strong><?= $escape($now->format('j')) ?></strong>
      <span class="dash-sheet-day"><?= $escape($weekdays[(int) $now->format('w')]) ?></span>
      <span class="dash-sheet-week">KW <?= $escape($now->format('W')) ?></span>
    </div>
  </header>

  <?php if ($data === null): ?>
  <section class="card dash-panel"><p class="muted">Die Übersicht konnte nicht geladen werden.</p></section>
  <?php else: ?>

  <?php if ($data['kpis'] !== []): ?>
  <section class="dash-ledger" aria-label="Kennzahlen" style="--dash-kpis: <?= count($data['kpis']) ?>">
    <?php foreach ($data['kpis'] as $kpi): ?>
    <a class="dash-kpi<?= !empty($kpi['alert']) ? ' is-alert' : '' ?>" href="<?= $escape($kpi['url']) ?>">
      <span class="dash-kpi-label"><?= $icon($kpi['icon']) ?><?= $escape($kpi['label']) ?></span>
      <strong class="dash-kpi-value"><?= $escape((string) $kpi['value']) ?></strong>
      <?php if (($kpi['money'] ?? null) !== null): ?><span class="dash-kpi-money"><?= $escape($money($kpi['money'])) ?><?php if (($kpi['moneyLabel'] ?? '') !== ''): ?> <small><?= $escape($kpi['moneyLabel']) ?></small><?php endif; ?></span><?php endif; ?>
      <span class="dash-kpi-hint"><?= $escape($kpi['hint']) ?></span>
    </a>
    <?php endforeach; ?>
  </section>
  <?php endif; ?>

  <div class="dash-grid">
    <div class="dash-main">
      <section class="card dash-panel dash-attention">
        <div class="section-heading"><div><h2><span class="section-icon" data-icon="circle-alert" aria-hidden="true"></span>Handlungsbedarf</h2></div>
          <?php if ($data['attention'] !== []): ?><span class="dash-count"><?= count($data['attention']) ?></span><?php endif; ?></div>
        <?php if ($data['attention'] === []): ?>
        <div class="dash-empty"><?= $icon('check', 'dash-empty-mark') ?><div><strong>Alles im Griff.</strong><p>Kein Handlungsbedarf – alle Vorgänge sind auf dem aktuellen Stand.</p></div></div>
        <?php else: ?>
        <ul class="dash-todo">
          <?php foreach ($data['attention'] as $item): ?>
          <li class="dash-todo-item level-<?= $escape($item['level']) ?>">
            <?= $icon($item['icon'], 'dash-todo-mark') ?>
            <div class="dash-todo-text"><strong><?= $escape($item['title']) ?></strong><?php if (($item['detail'] ?? '') !== ''): ?><span><?= $escape($item['detail']) ?></span><?php endif; ?></div>
            <a class="dash-link" href="<?= $escape($item['url']) ?>"><?= $escape($item['action']) ?><?= $icon('chevron-right') ?></a>
          </li>
          <?php endforeach; ?>
        </ul>
        <?php endif; ?>
      </section>

      <?php if ($data['open'] !== []): ?>
      <section class="card dash-panel dash-open" data-dash-tabs>
        <div class="section-heading"><div><h2><span class="section-icon" data-icon="clipboard-list" aria-hidden="true"></span>Offene Vorgänge</h2></div></div>
        <div class="dash-tabs" role="tablist" aria-label="Vorgangsarten">
          <?php foreach ($data['open'] as $index => $group): ?>
          <button type="button" class="dash-tab" role="tab" id="dash-tab-<?= $escape($group['key']) ?>" aria-controls="dash-pane-<?= $escape($group['key']) ?>" aria-selected="<?= $index === 0 ? 'true' : 'false' ?>" tabindex="<?= $index === 0 ? '0' : '-1' ?>"><?= $escape($group['label']) ?><span><?= (int) $group['total'] ?></span></button>
          <?php endforeach; ?>
        </div>
        <?php foreach ($data['open'] as $index => $group): ?>
        <div class="dash-pane" role="tabpanel" id="dash-pane-<?= $escape($group['key']) ?>" aria-labelledby="dash-tab-<?= $escape($group['key']) ?>"<?= $index === 0 ? '' : ' hidden' ?>>
          <ul class="dash-rows">
            <?php foreach ($group['rows'] as $row): $meta = implode(' · ', array_filter([$row['partner'], $row['object']], static fn ($part): bool => $part !== '')); ?>
            <li><a class="dash-row" href="<?= $escape($row['url']) ?>">
              <span class="dash-row-id"><?= $escape($row['type']) ?><?php if ($row['number'] !== ''): ?><b><?= $escape($row['number']) ?></b><?php endif; ?></span>
              <span class="dash-row-main"><strong><?= $escape($row['title']) ?></strong><?php if ($meta !== ''): ?><small><?= $escape($meta) ?></small><?php endif; ?></span>
              <span class="dash-row-status"><span class="status-badge <?= $escape($row['statusClass']) ?>"><?= $escape($row['status']) ?></span></span>
              <span class="dash-row-date"><?php if ($row['date'] !== null): ?><small><?= $escape($row['dateLabel']) ?></small><?= $escape($germanDate($row['date'])) ?><?php endif; ?></span>
              <span class="dash-row-amount"><?= $escape($money($row['amount'])) ?></span>
            </a></li>
            <?php endforeach; ?>
          </ul>
          <a class="dash-more" href="<?= $escape($group['url']) ?>"><?= $group['more'] > 0 ? 'Alle ' . (int) $group['total'] . ' anzeigen' : 'Zur Liste' ?><?= $icon('chevron-right') ?></a>
        </div>
        <?php endforeach; ?>
      </section>
      <?php endif; ?>
    </div>

    <aside class="dash-side">
      <?php if (is_array($data['week'])): $week = $data['week']; ?>
      <section class="card dash-panel dash-week">
        <div class="section-heading"><div><h2><span class="section-icon" data-icon="clock-3" aria-hidden="true"></span>Meine Woche</h2></div>
          <?php if ($week['available']): ?><span class="status-badge <?= $escape($week['statusClass']) ?>"><?= $escape($week['status']) ?></span><?php endif; ?></div>
        <?php if (!$week['available']): ?>
        <p class="muted"><?= $escape($week['message']) ?></p>
        <?php else: ?>
        <div class="dash-week-figures">
          <div class="is-main"><small>Diese Woche</small><strong><?= $escape($hours($week['totalMinutes'])) ?></strong></div>
          <div><small>Heute</small><strong><?= $escape($hours($week['todayMinutes'])) ?></strong></div>
          <div><small>Fahrzeit</small><strong><?= $escape($hours($week['travelMinutes'])) ?></strong></div>
        </div>
        <ol class="dash-bars" aria-label="Arbeitszeit je Tag">
          <?php foreach ($week['days'] as $day): $height = (int) round($day['minutes'] / max(1, $week['maxMinutes']) * 100); ?>
          <li class="<?= trim(($day['isToday'] ? 'is-today ' : '') . ($day['isFuture'] ? 'is-future ' : '') . ($day['minutes'] === 0 ? 'is-empty' : '')) ?>" title="<?= $escape($day['label'] . ' ' . $germanDate($day['date']) . ': ' . $hours($day['minutes']) . ($day['absences'] !== [] ? ' · ' . implode(', ', $day['absences']) : '')) ?>">
            <span class="dash-bar-value"><?= $day['minutes'] > 0 ? $escape(number_format($day['minutes'] / 60, 1, ',', '')) : ($day['absences'] !== [] ? $escape(mb_substr($day['absences'][0], 0, 4)) : '') ?></span>
            <span class="dash-bar"><span style="height: <?= $height ?>%"></span></span>
            <span class="dash-bar-label"><?= $escape($day['label']) ?></span>
          </li>
          <?php endforeach; ?>
        </ol>
        <a class="dash-more" href="/time-tracking">Zur Zeiterfassung<?= $icon('chevron-right') ?></a>
        <?php endif; ?>
      </section>
      <?php endif; ?>

      <?php if ($data['recent'] !== []): ?>
      <section class="card dash-panel dash-recent">
        <div class="section-heading"><div><h2><span class="section-icon" data-icon="history" aria-hidden="true"></span>Zuletzt geändert</h2></div></div>
        <ul class="dash-recent-list">
          <?php foreach ($data['recent'] as $item): ?>
          <li><a href="<?= $escape($item['url']) ?>">
            <?= $icon($item['icon'], 'dash-recent-mark') ?>
            <span class="dash-recent-text"><strong><?= $escape($item['label']) ?></strong><small><?= $escape($item['type'] . ($item['detail'] !== '' ? ' · ' . $item['detail'] : '')) ?></small></span>
            <time datetime="<?= $escape($item['updatedAt']) ?>"><?= $escape($relative($item['updatedAt'])) ?></time>
          </a></li>
          <?php endforeach; ?>
        </ul>
      </section>
      <?php endif; ?>
    </aside>
  </div>
  <?php endif; ?>
</div>
<script src="/assets/dashboard.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/dashboard.js')) ?>" defer></script>
