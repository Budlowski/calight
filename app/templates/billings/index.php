<?php $title = 'Abrechnungen'; $contentClass = 'content-wide'; $canWrite = $canWrite && $moduleEnabled('billing'); ?>
<div id="billings-app" class="overview-page" data-csrf="<?= $escape($csrfToken) ?>" data-can-write="<?= $canWrite ? '1' : '0' ?>">
    <div class="page-heading">
        <div>
            <h1>Abrechnungen</h1>
            <p class="muted">Abrechnungen vorbereiten und Rechnungen aus der Buchhaltungssoftware je Auftrag erfassen.</p>
        </div>
        <?php if ($canWrite): ?>
        <div class="form-actions">
            <button class="button button-light" type="button" data-record data-icon="file-up">Bestehende Rechnung erfassen</button>
            <button class="button" type="button" data-new data-icon="plus">Abrechnung vorbereiten</button>
        </div>
        <?php endif; ?>
    </div>
    <div class="notice" data-message role="status" hidden></div>
    <div class="overview-toolbar">
        <input type="search" data-search placeholder="Nummer, Rechnungsnummer, Kunde, Auftrag, Objekt oder Bezeichnung durchsuchen">
        <select data-status-filter aria-label="Status">
            <option value="">Alle außer verworfene</option>
            <option value="open">Offen (Entwurf oder vorbereitet)</option>
            <option value="draft">Entwürfe</option>
            <option value="prepared">Vorbereitet, Rechnung fehlt</option>
            <option value="booked">Rechnung erfasst</option>
            <option value="discarded">Verworfen</option>
            <option value="all">Alle einschließlich verworfene</option>
        </select>
        <select data-kind-filter aria-label="Belegart"><option value="">Alle Belegarten</option></select>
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
    <div class="overview-results" data-list aria-live="polite"></div>
</div>
<script src="/assets/billing-ui.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/billing-ui.js')) ?>" defer></script>
<script src="/assets/services-model.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/services-model.js')) ?>" defer></script><script src="/assets/order-services.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/order-services.js')) ?>" defer></script>
<script src="/assets/billings.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/billings.js')) ?>" defer></script>
