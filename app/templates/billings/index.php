<?php
$title = 'Abrechnungen';
$contentClass = 'content-wide';
$canWrite = $canWrite && $moduleEnabled('billing');
$tab = ($tab ?? 'orders') === 'documents' ? 'documents' : 'orders';
$asset = static fn (string $file): string => '/assets/' . $file . '?v=' . (string) filemtime(dirname(__DIR__, 2) . '/public/assets/' . $file);
// Phase 5.8.1: zwei Reiter mit eigener Adresse; Suche, Filter, Sortierung und Seite bleiben je Reiter erhalten.
$billingTabs = ['orders' => ['/billings', 'Auftragsübersicht'], 'documents' => ['/billings/documents', 'Belege']];
?>
<div id="billings-app" class="overview-page billings-page" data-tab="<?= $escape($tab) ?>" data-csrf="<?= $escape($csrfToken) ?>" data-can-write="<?= $canWrite ? '1' : '0' ?>">
    <div class="page-heading">
        <div>
            <h1>Abrechnungen</h1>
            <p class="muted"><?= $tab === 'orders'
                ? 'Kaufmännischer Stand aller Aufträge: Prognose, Abgerechnet, Vorbereitet und jetzt Abrechenbares.'
                : 'Alle Abrechnungen und Rechnungen mit Belegdatum, Status und Summen des gewählten Zeitraums.' ?></p>
        </div>
        <?php if ($canWrite): ?>
        <div class="form-actions">
            <button class="button button-light" type="button" data-record data-icon="file-up">Bestehende Rechnung erfassen</button>
            <button class="button" type="button" data-new data-icon="plus">Abrechnung vorbereiten</button>
        </div>
        <?php endif; ?>
    </div>
    <nav class="tabs billing-tabs" aria-label="Abrechnungsbereiche">
        <?php foreach ($billingTabs as $key => [$href, $label]): ?>
        <a class="tab-button<?= $key === $tab ? ' active' : '' ?>" href="<?= $escape($href) ?>" data-billing-tab="<?= $escape($key) ?>"<?= $key === $tab ? ' aria-current="page"' : '' ?>><?= $escape($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if (!$moduleEnabled('billing')): ?>
    <p class="notice notice-warning">Das Abrechnungsmodul ist deaktiviert. Kennzahlen und Belege bleiben lesbar; neue Abrechnungen sind nicht möglich.</p>
    <?php endif; ?>
    <div class="notice" data-message role="status" hidden></div>
    <section class="billing-kpi-box" data-kpis aria-label="Kennzahlen der Auswahl" aria-live="polite"></section>
    <?php if ($tab === 'orders'): ?>
    <div class="overview-toolbar">
        <input type="search" data-search placeholder="Auftrag, Bezeichnung, Kunde, Objekt oder Angebotsnummer durchsuchen" aria-label="Aufträge durchsuchen">
        <select data-state-filter aria-label="Ansicht">
            <option value="">Kaufmännisch offen</option>
            <option value="billable">Jetzt abrechenbar</option>
            <option value="prepared">Vorbereitet</option>
            <option value="attention">Handlungsbedarf</option>
            <option value="drafts">Mit Entwürfen</option>
            <option value="completed_open">Operativ abgeschlossen, kaufmännisch offen</option>
            <option value="unassigned">Offene Leistungszuordnung</option>
            <option value="undecided">Ungeklärte Mengen</option>
            <option value="open_progress">Nicht verrechnete Abschläge</option>
            <option value="closed">Kaufmännisch abgeschlossen</option>
            <option value="all">Alle Aufträge</option>
        </select>
        <select data-customer-filter aria-label="Kunde"><option value="">Alle Kunden</option></select>
        <select data-type-filter aria-label="Auftragsart">
            <option value="">Alle Auftragsarten</option>
            <option value="offer">Angebotsaufträge</option>
            <option value="regie">Regieaufträge</option>
        </select>
        <select data-status-filter aria-label="Auftragsstatus">
            <option value="">Alle Auftragsstatus</option>
            <option value="open">Offen</option>
            <option value="in_progress">In Bearbeitung</option>
            <option value="completed">Abgeschlossen</option>
        </select>
        <select data-sort aria-label="Sortierung"></select>
        <button class="button button-light" type="button" data-reset data-icon="refresh-cw">Zurücksetzen</button>
        <div class="view-switch" role="group" aria-label="Ansicht">
            <button class="icon-button" type="button" data-list-view="table" data-icon="list" title="Tabelle" aria-label="Tabellenansicht"></button>
            <button class="icon-button" type="button" data-list-view="cards" data-icon="layout-grid" title="Karten" aria-label="Kartenansicht"></button>
        </div>
    </div>
    <?php else: ?>
    <div class="overview-toolbar">
        <input type="search" data-search placeholder="Nummer, Rechnungsnummer, Kunde, Auftrag, Objekt oder Bezeichnung durchsuchen" aria-label="Belege durchsuchen">
        <select data-period aria-label="Zeitraum">
            <option value="">Alle Zeiträume</option>
            <option value="month">Aktueller Monat</option>
            <option value="last_month">Letzter Monat</option>
            <option value="quarter">Aktuelles Quartal</option>
            <option value="year">Aktuelles Jahr</option>
            <option value="last_year">Vorjahr</option>
            <option value="custom">Benutzerdefiniert</option>
        </select>
        <select data-status-filter aria-label="Status">
            <option value="">Alle außer verworfene</option>
            <option value="open">Offen (Entwurf oder vorbereitet)</option>
            <option value="draft">Entwürfe</option>
            <option value="prepared">Vorbereitet, Rechnung fehlt</option>
            <option value="booked">Rechnung erfasst</option>
            <option value="discarded">Verworfen</option>
            <option value="all">Alle einschließlich verworfene</option>
        </select>
        <input type="date" data-from-filter aria-label="Belegdatum von">
        <input type="date" data-to-filter aria-label="Belegdatum bis">
        <select data-kind-filter aria-label="Belegart"><option value="">Alle Belegarten</option></select>
        <select data-source-filter aria-label="Herkunft">
            <option value="">Eigene und externe</option>
            <option value="own">Eigene Rechnungen (Calight)</option>
            <option value="external">Extern erstellte Rechnungen</option>
        </select>
        <select data-customer-filter aria-label="Kunde"><option value="">Alle Kunden</option></select>
        <select data-order-filter aria-label="Auftrag"><option value="">Alle Aufträge</option></select>
        <select data-issue-filter aria-label="Hinweise">
            <option value="">Alle Hinweise</option>
            <option value="difference">Mit Betragsdifferenz</option>
            <option value="nofile">Ohne Rechnungs-PDF</option>
            <option value="unclassified">Differenz ungeklärt</option>
            <option value="unassigned">Ohne oder teilweise Leistungszuordnung</option>
        </select>
        <select data-correction-filter aria-label="Korrekturen">
            <option value="">Alle Korrekturstände</option>
            <option value="corrected">Korrigiert oder storniert</option>
            <option value="cancelled">Storniert</option>
            <option value="corrections">Korrekturen und Stornos</option>
            <option value="replacement">Ersatzrechnungen und Gutschriften des Auftraggebers</option>
            <option value="write_off">Ausbuchungen</option>
        </select>
        <select data-sort aria-label="Sortierung"></select>
        <button class="button button-light" type="button" data-reset data-icon="refresh-cw">Zurücksetzen</button>
        <div class="view-switch" role="group" aria-label="Ansicht">
            <button class="icon-button" type="button" data-list-view="table" data-icon="list" title="Tabelle" aria-label="Tabellenansicht"></button>
            <button class="icon-button" type="button" data-list-view="cards" data-icon="layout-grid" title="Karten" aria-label="Kartenansicht"></button>
        </div>
    </div>
    <?php endif; ?>
    <div class="overview-results" data-list aria-live="polite"></div>
</div>
<script src="<?= $escape($asset('billing-ui.js')) ?>" defer></script>
<script src="<?= $escape($asset('services-model.js')) ?>" defer></script><script src="<?= $escape($asset('order-services.js')) ?>" defer></script>
<script src="<?= $escape($asset('billing-kpis.js')) ?>" defer></script>
<script src="<?= $escape($asset($tab === 'orders' ? 'billing-orders.js' : 'billings.js')) ?>" defer></script>
