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
// Zentraler Geldformatierer des Dienstes (rundet kaufmännisch statt abzuschneiden).
$money = static fn (?string $value): string => \App\Application\DashboardService::money($value);
// Stunden wie in der Zeiterfassung: „7:30 h“.
$hours = static fn (int $minutes): string => intdiv($minutes, 60) . ':' . str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT) . ' h';
$clock = static fn (int $minutes): string => intdiv($minutes, 60) . ':' . str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT);
$germanDate = static fn (?string $date): string => $date !== null && strlen($date) >= 10 ? substr($date, 8, 2) . '.' . substr($date, 5, 2) . '.' : '';
$relative = static function (string $timestamp) use ($now): string {
    try { $time = new DateTimeImmutable($timestamp); } catch (Throwable) { return ''; }
    $time = $time->setTimezone($now->getTimezone());
    $seconds = $now->getTimestamp() - $time->getTimestamp();
    if ($seconds >= 0 && $seconds < 3600) return 'vor ' . max(1, intdiv($seconds, 60)) . ' Min.';
    if ($time->format('Y-m-d') === $now->format('Y-m-d')) return 'heute, ' . $time->format('H:i');
    if ($time->format('Y-m-d') === $now->modify('-1 day')->format('Y-m-d')) return 'gestern, ' . $time->format('H:i');
    return $time->format('d.m.Y');
};
$icon = static fn (string $name, string $class = ''): string => '<span class="' . trim('dash-icon ' . $class) . '" data-icon="' . htmlspecialchars($name, ENT_QUOTES) . '" aria-hidden="true"></span>';
$dateText = $weekdays[(int) $now->format('w')] . ', ' . $now->format('j') . '. ' . $months[(int) $now->format('n') - 1] . ' ' . $now->format('Y');
$attentionVisible = 5;
?>
<div class="dash">
  <header class="dash-hero">
    <div class="dash-hero-text">
      <p class="dash-eyebrow"><?= $escape($dateText) ?></p>
      <h1><?= $escape($greeting . ($firstName !== '' ? ', ' . $firstName : '')) ?></h1>
      <?php if (($data['summary'] ?? '') !== ''): ?><p class="dash-summary"><?= $escape($data['summary']) ?></p><?php endif; ?>
      <?php if (($data['quickActions'] ?? []) !== []): ?>
      <?php $visibleActions = array_slice($data['quickActions'], 0, \App\Application\DashboardService::VISIBLE_ACTIONS); $moreActions = array_slice($data['quickActions'], \App\Application\DashboardService::VISIBLE_ACTIONS); ?>
      <nav class="dash-actions" aria-label="Schnellaktionen">
        <?php foreach ($visibleActions as $action): ?>
        <a class="dash-action<?= !empty($action['primary']) ? ' is-primary' : '' ?>" href="<?= $escape($action['url']) ?>"><?= $icon($action['icon']) ?><span><?= $escape($action['label']) ?></span></a>
        <?php endforeach; ?>
        <?php if ($moreActions !== []): ?>
        <details class="dash-actions-more">
          <summary class="dash-action"><?= $icon('ellipsis') ?><span>Weitere</span></summary>
          <div class="dash-actions-menu"><?php foreach ($moreActions as $action): ?><a href="<?= $escape($action['url']) ?>"><?= $icon($action['icon']) ?><span><?= $escape($action['label']) ?></span></a><?php endforeach; ?></div>
        </details>
        <?php endif; ?>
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

  <?php // Neue Installation: keine Leiste voller Nullen, sondern der Einstieg unter „Handlungsbedarf“.
  if ($data['kpis'] !== [] && empty($data['isEmpty'])): ?>
  <?php // Spaltenzahl als Klasse: die Content-Security-Policy (style-src 'self') blockiert Inline-Styles. ?>
  <section class="dash-ledger dash-kpis-<?= count($data['kpis']) ?>" aria-label="Kennzahlen">
    <?php foreach ($data['kpis'] as $kpi): ?>
    <a class="dash-kpi<?= !empty($kpi['alert']) ? ' is-alert' : '' ?><?= !empty($kpi['isMoney']) ? ' is-money' : '' ?><?= !empty($kpi['accent']) ? ' is-accent' : '' ?>" href="<?= $escape($kpi['url']) ?>"<?php if (($kpi['definition'] ?? '') !== ''): ?> title="<?= $escape($kpi['definition']) ?>"<?php endif; ?>>
      <span class="dash-kpi-label"><?= $icon($kpi['icon']) ?><?= $escape($kpi['label']) ?></span>
      <strong class="dash-kpi-value"><?= $escape((string) $kpi['value']) ?></strong>
      <?php if (($kpi['money'] ?? null) !== null): ?><span class="dash-kpi-money"><?= $escape($money($kpi['money'])) ?><?php if (($kpi['moneyLabel'] ?? '') !== ''): ?> <small><?= $escape($kpi['moneyLabel']) ?></small><?php endif; ?></span><?php endif; ?>
      <span class="dash-kpi-hint"><?= $escape($kpi['hint']) ?></span>
    </a>
    <?php endforeach; ?>
  </section>
  <?php endif; ?>

  <?php // RC-001: Einrichtungs-Checkliste (nur Administratoren, verschwindet nach vollständiger Einrichtung, ausblendbar).
  if (($data['setup'] ?? null) !== null): $setup = $data['setup']; ?>
  <section class="card dash-panel dash-setup" aria-labelledby="dash-setup-title" data-dash-setup hidden>
    <div class="section-heading"><div><h2 id="dash-setup-title"><span class="section-icon" data-icon="clipboard-check" aria-hidden="true"></span>Einrichtung</h2></div>
      <button class="button button-light button-small" type="button" data-dash-setup-dismiss>Ausblenden</button></div>
    <p class="muted dash-setup-progress"><?= $escape($setup['done'] . ' von ' . $setup['total'] . ' Schritten erledigt') ?></p>
    <ul class="dash-setup-list">
      <?php foreach ($setup['steps'] as $step): ?>
      <li class="dash-setup-step<?= $step['done'] ? ' is-done' : '' ?>">
        <?= $step['done'] ? $icon('check', 'dash-setup-mark') : '<span class="dash-setup-mark" aria-hidden="true"></span>' ?>
        <span><?php if ($step['done']): ?><span class="visually-hidden">Erledigt: </span><?php endif; ?><a href="<?= $escape($step['url']) ?>"><?= $escape($step['label']) ?></a><small><?= $escape($step['hint']) ?></small></span>
      </li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php endif; ?>

  <div class="dash-grid">
    <div class="dash-main">
      <section class="card dash-panel dash-attention" aria-labelledby="dash-attention-title">
        <div class="section-heading"><div><h2 id="dash-attention-title"><span class="section-icon" data-icon="circle-alert" aria-hidden="true"></span>Handlungsbedarf</h2></div>
          <?php if ($data['attention'] !== []): ?><span class="dash-count is-<?= $escape((string) $data['attentionLevel']) ?>" title="<?= count($data['attention']) === 1 ? '1 Hinweis' : count($data['attention']) . ' Hinweise' ?>"><?= count($data['attention']) ?></span><?php endif; ?></div>
        <?php if ($data['attention'] === [] && !empty($data['isEmpty'])): ?>
        <div class="dash-empty dash-welcome"><?= $icon('layout-grid', 'dash-empty-mark') ?><div><strong>Willkommen bei Calight.</strong>
          <p>Noch sind keine Angebote, Aufträge oder Objekte angelegt. Hinterlegen Sie zuerst Firmendaten und Stammdaten, legen Sie Kunden an und beginnen Sie mit einem Angebot oder einem Regieauftrag. Kennzahlen, Handlungsbedarf und offene Vorgänge erscheinen hier automatisch.</p>
          <?php if (($data['quickActions'] ?? []) !== []): ?><p class="dash-welcome-actions"><?php foreach (array_slice($data['quickActions'], 0, 2) as $action): ?><a class="button button-light button-small" href="<?= $escape($action['url']) ?>" data-icon="<?= $escape($action['icon']) ?>"><?= $escape($action['label']) ?></a><?php endforeach; ?></p><?php endif; ?>
        </div></div>
        <?php elseif ($data['attention'] === []): ?>
        <div class="dash-empty"><?= $icon('check', 'dash-empty-mark') ?><div><strong>Alles im Griff.</strong><p>Kein Handlungsbedarf – alle Vorgänge sind auf dem aktuellen Stand.</p></div></div>
        <?php else: ?>
        <?php $renderItem = static function (array $item) use ($escape, $icon): string {
            return '<li class="dash-todo-item level-' . $escape($item['level']) . '">' . $icon($item['icon'], 'dash-todo-mark')
                . '<div class="dash-todo-text"><strong>' . $escape($item['title']) . '</strong>'
                . ($item['detail'] !== '' ? '<span>' . $escape($item['detail']) . '</span>' : '')
                . ($item['meta'] !== '' ? '<small>' . $escape($item['meta']) . '</small>' : '') . '</div>'
                . '<a class="dash-link" href="' . $escape($item['url']) . '">' . $escape($item['action']) . $icon('chevron-right') . '</a></li>';
        }; ?>
        <ul class="dash-todo">
          <?php foreach (array_slice($data['attention'], 0, $attentionVisible) as $item): ?><?= $renderItem($item) ?><?php endforeach; ?>
        </ul>
        <?php if (count($data['attention']) > $attentionVisible): $rest = array_slice($data['attention'], $attentionVisible); ?>
        <details class="dash-todo-more">
          <summary><?= count($rest) === 1 ? '1 weiterer Hinweis' : count($rest) . ' weitere Hinweise' ?></summary>
          <ul class="dash-todo"><?php foreach ($rest as $item): ?><?= $renderItem($item) ?><?php endforeach; ?></ul>
        </details>
        <?php endif; ?>
        <?php endif; ?>
      </section>

      <?php if ($data['open'] !== []): ?>
      <section class="card dash-panel dash-open" data-dash-tabs aria-labelledby="dash-open-title">
        <div class="section-heading"><div><h2 id="dash-open-title"><span class="section-icon" data-icon="clipboard-list" aria-hidden="true"></span>Offene Vorgänge</h2></div></div>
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
              <span class="dash-row-id"><?php if ($group['key'] === 'all'): ?><?= $escape($row['type']) ?><?php endif; ?><?php if ($row['number'] !== ''): ?><b><?= $escape($row['number']) ?></b><?php endif; ?></span>
              <span class="dash-row-main"><strong><?= $escape($row['title']) ?></strong><?php if ($meta !== ''): ?><small><?= $escape($meta) ?></small><?php endif; ?></span>
              <span class="dash-row-status"><span class="status-badge <?= $escape($row['statusClass']) ?>"><?= $escape($row['status']) ?></span></span>
              <span class="dash-row-date"><?php if ($row['date'] !== null): ?><small><?= $escape($row['dateLabel']) ?></small><?= $escape($germanDate($row['date'])) ?><?php endif; ?></span>
              <span class="dash-row-amount"><?= $escape($money($row['amount'])) ?></span>
            </a></li>
            <?php endforeach; ?>
          </ul>
          <?php if ($group['key'] === 'all'): ?>
          <nav class="dash-pane-foot" aria-label="Alle offenen Vorgänge je Bereich">
            <span><?= $group['more'] > 0 ? 'Die ' . count($group['rows']) . ' zuletzt geänderten von ' . (int) $group['total'] . ' · vollständig in:' : 'Vollständig in:' ?></span>
            <?php foreach ($group['links'] as $link): ?><a href="<?= $escape($link['url']) ?>"><?= $escape($link['label']) ?></a><?php endforeach; ?>
          </nav>
          <?php else: ?>
          <div class="dash-pane-foot"><a class="dash-more" href="<?= $escape($group['url']) ?>"><?= $group['more'] > 0 ? 'Alle ' . (int) $group['total'] . ' anzeigen' : 'Zur Liste' ?><?= $icon('chevron-right') ?></a></div>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </section>
      <?php endif; ?>
    </div>

    <aside class="dash-side">
      <?php if (is_array($data['week'])): $week = $data['week']; ?>
      <section class="card dash-panel dash-week" id="woche" data-dash-week aria-labelledby="dash-week-title">
        <div class="step-section-heading dash-week-head">
          <span class="section-icon" data-icon="clock-3" aria-hidden="true"></span>
          <div>
            <h2 id="dash-week-title" tabindex="-1"><?= $week['isCurrent'] ? 'Meine Woche' : 'Meine Woche · KW ' . (int) $week['isoWeek'] ?></h2>
            <small><?= $week['isCurrent'] ? 'KW ' . (int) $week['isoWeek'] . ' · ' : '' ?><?= $escape($week['rangeLabel']) ?></small>
          </div>
          <nav class="step-section-actions dash-week-nav" aria-label="Woche wechseln">
            <?php if (!$week['isCurrent']): ?><a class="button button-light button-small" href="/dashboard#woche" data-week-nav data-icon="calendar-days" aria-label="Zur aktuellen Woche">Aktuelle Woche</a><?php endif; ?>
            <a class="icon-button dash-week-prev" href="/dashboard?week=<?= $escape($week['previous']) ?>#woche" data-week-nav data-icon="chevron-right" title="Vorherige Woche" aria-label="Vorherige Woche"></a>
            <a class="icon-button" href="/dashboard?week=<?= $escape($week['next']) ?>#woche" data-week-nav data-icon="chevron-right" title="Nächste Woche" aria-label="Nächste Woche"></a>
          </nav>
        </div>
        <?php if (!$week['available']): ?>
        <p class="muted"><?= $escape($week['message']) ?></p>
        <?php if (($week['setupUrl'] ?? null) !== null): ?><p><a class="button button-light button-small" href="<?= $escape($week['setupUrl']) ?>" data-icon="users">Mitarbeiter zuordnen</a></p><?php endif; ?>
        <?php else: ?>
        <?php if ($week['bookedDays'] > 0): ?>
        <div class="dash-week-figures">
          <div class="is-main"><small><?= $week['isCurrent'] ? 'Diese Woche' : 'Woche' ?></small><strong><?= $escape($hours($week['totalMinutes'])) ?></strong></div>
          <?php if ($week['todayMinutes'] !== null): ?><div><small>Heute</small><strong><?= $escape($hours($week['todayMinutes'])) ?></strong></div><?php endif; ?>
          <?php if ($week['travelMinutes'] > 0): ?><div><small>Davon Reisezeit</small><strong><?= $escape($hours($week['travelMinutes'])) ?></strong></div><?php endif; ?>
          <span class="status-badge <?= $escape($week['statusClass']) ?>"><?= $escape($week['status']) ?></span>
        </div>
        <?php endif; ?>
        <?php if ($week['bookedDays'] === 0): ?>
        <ol class="dash-days" aria-label="Tage der Woche">
          <?php foreach ($week['days'] as $day): ?>
          <li><a class="<?= trim(($day['isToday'] ? 'is-today ' : '') . ($day['isFuture'] ? 'is-future' : '')) ?>" href="<?= $escape($day['url']) ?>" title="<?= $escape($day['label'] . ' ' . $germanDate($day['date']) . ($day['absences'] !== [] ? ' · ' . implode(', ', $day['absences']) : ' · keine Buchungen')) ?>">
            <b><?= $escape($day['label']) ?></b><span><?= $escape(substr($day['date'], 8, 2)) ?></span><?php if ($day['absences'] !== []): ?><small><?= $escape(mb_substr($day['absences'][0], 0, 6)) ?></small><?php endif; ?>
          </a></li>
          <?php endforeach; ?>
        </ol>
        <p class="dash-week-empty"><?= $week['isCurrent'] ? 'Für diese Woche ist noch keine Arbeitszeit gebucht. Einen Tag wählen, um Zeiten zu erfassen.' : 'In dieser Woche wurde keine Arbeitszeit gebucht.' ?></p>
        <?php else: ?>
        <ol class="dash-bars" aria-label="Arbeitszeit je Tag">
          <?php foreach ($week['days'] as $day): $height = (int) round($day['minutes'] / max(1, $week['maxMinutes']) * 100); ?>
          <li><a class="<?= trim(($day['isToday'] ? 'is-today ' : '') . ($day['isFuture'] ? 'is-future ' : '') . ($day['minutes'] === 0 ? 'is-empty' : '')) ?>" href="<?= $escape($day['url']) ?>" title="<?= $escape($day['label'] . ' ' . $germanDate($day['date']) . ': ' . $hours($day['minutes']) . ($day['absences'] !== [] ? ' · ' . implode(', ', $day['absences']) : '') . ' – Tagesansicht öffnen') ?>">
            <span class="dash-bar-value"><?= $day['minutes'] > 0 ? $escape($clock($day['minutes'])) : ($day['absences'] !== [] ? $escape(mb_substr($day['absences'][0], 0, 6)) : '') ?></span>
            <span class="dash-bar"><span class="dash-bar-h<?= $day['minutes'] > 0 ? max(5, (int) (round($height / 5) * 5)) : 0 ?>"></span></span>
            <span class="dash-bar-label"><?= $escape($day['label']) ?></span>
          </a></li>
          <?php endforeach; ?>
        </ol>
        <?php endif; ?>
        <div class="dash-pane-foot"><a class="dash-more" href="<?= $escape($week['weekUrl']) ?>">In der Zeiterfassung öffnen<?= $icon('chevron-right') ?></a></div>
        <?php endif; ?>
      </section>
      <?php endif; ?>

      <?php if ($data['recent'] !== []): ?>
      <section class="card dash-panel dash-recent" aria-labelledby="dash-recent-title">
        <div class="section-heading"><div><h2 id="dash-recent-title"><span class="section-icon" data-icon="history" aria-hidden="true"></span>Zuletzt geändert</h2></div></div>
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
