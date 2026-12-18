<?php
// Schlanke Einstiegsansicht: Begrüßung und direkte Wege in die Arbeitsbereiche (nur mit Recht und
// aktivem Modul). Bewusst kein Kennzahlen-Dashboard; Daten stehen in den jeweiligen Modulen.
$title = 'Übersicht';
$can = static fn (string $permission): bool => \App\Http\Session::can($permission);
$hour = (int) (new DateTimeImmutable())->format('G');
$greeting = $hour < 11 ? 'Guten Morgen' : ($hour < 18 ? 'Guten Tag' : 'Guten Abend');
$weekdays = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];
$today = new DateTimeImmutable();
$workTracking = $moduleEnabled('work_tracking');
$groups = [
    'Auftragsabwicklung' => [
        ['/offers', 'file-text', 'Angebote', 'Entwürfe kalkulieren, abgeben, Revisionen', $can('offers.read')],
        ['/orders', 'clipboard-list', 'Aufträge', 'Angebots- und Regieaufträge, Nachträge', $can('orders.read')],
        ['/measurements', 'ruler', 'Aufmaße', 'Mengen zu Auftragspositionen erfassen', $can('measurements.read')],
        ['/purchase-orders', 'shopping-cart', 'Bestellungen', 'Material beim Lieferanten bestellen', $moduleEnabled('procurement') && $can('purchases.read')],
    ],
    'Arbeitserfassung' => [
        ['/time-tracking', 'clock-3', 'Zeiterfassung', 'Arbeitszeiten buchen und freigeben', $workTracking && $can('timesheet.own')],
        ['/daily-reports', 'calendar-days', 'Tagesberichte', 'Tätigkeiten, Material und Fotos je Tag', $workTracking && $can('reports.read')],
        ['/work-reports', 'clipboard-check', 'Rapporte', 'Regieleistungen nachweisen und unterschreiben', $workTracking && $can('workreports.read')],
    ],
    'Stamm und Ablage' => [
        ['/contacts', 'contact', 'Kontakte', 'Kunden, Lieferanten und Ansprechpartner', $can('contacts.read')],
        ['/projects', 'folder-kanban', 'Objekte', 'Bauvorhaben und Liegenschaften', $can('projects.read')],
        ['/documents', 'files', 'Dokumente', 'PDFs und Anhänge aller Vorgänge', $can('documents.read')],
    ],
];
?>
<div class="dashboard">
    <header class="page-heading dashboard-heading">
        <div>
            <p class="eyebrow"><?= $escape($weekdays[(int) $today->format('w')] . ', ' . $today->format('d.m.Y')) ?></p>
            <h1><?= $escape($greeting . ($currentUser !== null ? ', ' . (string) ($currentUser['displayName'] ?? '') : '')) ?></h1>
        </div>
    </header>
    <div class="dashboard-groups">
        <?php foreach ($groups as $label => $links): $links = array_filter($links, static fn (array $link): bool => $link[4]); if ($links === []) continue; ?>
            <section class="dashboard-group" aria-label="<?= $escape($label) ?>">
                <h2 class="eyebrow"><?= $escape($label) ?></h2>
                <ul class="dashboard-links">
                    <?php foreach ($links as [$href, $icon, $name, $hint]): ?>
                        <li><a href="<?= $escape($href) ?>"><span class="ui-icon icon-<?= $escape($icon) ?>" aria-hidden="true"></span><span><strong><?= $escape($name) ?></strong><small><?= $escape($hint) ?></small></span></a></li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endforeach; ?>
    </div>
</div>
