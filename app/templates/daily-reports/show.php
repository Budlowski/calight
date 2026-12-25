<?php $title='Tagesbericht';$contentClass='content-wide';
// Gleicher Editor in Büro- und mobiler Oberfläche ($mobile): mobil ohne Brotkrümel und ohne Büroaktionen.
$mobile=(bool)($mobile??false); ?>
<div id="daily-report-detail" class="detail-page" data-id="<?= $escape($reportId) ?>" data-csrf="<?= $escape($csrfToken) ?>">
    <?php if($mobile): ?><nav class="mobile-back" aria-label="Zurück"><a href="/mobile/daily-reports">‹ Tagesberichte</a></nav><div hidden><span data-order-crumb></span><span data-current-crumb></span></div>
    <?php else: ?><nav class="breadcrumb" aria-label="Brotkrümelnavigation"><ol><li><a href="/daily-reports">Tagesberichte</a></li><li data-order-crumb hidden></li><li aria-current="page" data-current-crumb>Tagesbericht</li></ol></nav><?php endif; ?>
    <section class="card order-header-card">
    <div class="page-heading order-detail-heading">
        <div><h1 data-title>Tagesbericht</h1><p class="muted" data-meta>Bericht wird geladen …</p></div>
        <div class="order-detail-actions report-head-actions">
            <span class="status-badge" data-status hidden></span>
            <button class="button" type="submit" form="daily-report-form" data-save data-icon="save" hidden>Speichern</button>
            <button class="button button-light" type="button" data-action="submit" data-icon="file-up" hidden>Einreichen</button>
            <?php if(!$mobile): ?><button class="button" type="button" data-action="approve" data-icon="clipboard-check" hidden>Festschreiben</button><?php endif; ?>
            <span data-pdf-host><a class="button button-light" href="/api/daily-reports/<?= $escape(rawurlencode($reportId)) ?>/pdf" target="_blank" rel="noopener" data-icon="file-down">PDF</a></span>
            <?php if(!$mobile): // Büroaufgaben (Festschreiben, Zurückgeben, Wieder öffnen, Stornieren) nur in der Büroansicht. ?>
            <button class="button button-light" type="button" data-action="return" data-icon="undo-2" hidden>Zurückgeben</button>
            <button class="button button-light" type="button" data-action="reopen" data-icon="undo-2" hidden>Wieder öffnen</button>
            <button class="button button-danger-light" type="button" data-action="cancel" data-icon="trash" hidden>Stornieren</button>
            <?php endif; ?>
            <button class="button button-danger-light" type="button" data-delete data-icon="trash" hidden>Löschen</button>
        </div>
    </div>
    </section>
    <div class="notice" data-message role="status" hidden></div>
    <form id="daily-report-form" class="card form-stack detail-form-card" novalidate>
        <section class="report-form-section">
            <div class="step-section-heading"><span class="section-icon" data-icon="clipboard-list" aria-hidden="true"></span><div><h2>Zuordnung und Grunddaten</h2></div></div>
            <div class="report-assignment-box" data-assignment></div>
            <div class="report-head-grid">
                <label><span class="field-label">Berichtsdatum <span aria-hidden="true">*</span></span><input name="reportDate" type="date" required></label>
                <label><span class="field-label">Bezeichnung (optional)</span><input name="title" maxlength="200"></label>
            </div>
        </section>
        <section class="report-form-section">
            <div class="step-section-heading"><span class="section-icon" data-icon="wrench" aria-hidden="true"></span><div><h2>Tätigkeitsbeschreibung</h2><small>Ausgeführte Arbeiten dokumentieren</small></div></div>
            <label><span class="field-label">Tätigkeitsbeschreibung <span aria-hidden="true">*</span></span><textarea name="activities" rows="4" maxlength="10000" required></textarea></label>
        </section>
        <section class="report-form-section">
            <div class="step-section-heading"><span class="section-icon" data-icon="info" aria-hidden="true"></span><div><h2>Bemerkungen</h2><small>Optionale ergänzende Hinweise</small></div></div>
            <label><span class="field-label">Bemerkungen (optional)</span><textarea name="notes" rows="3" maxlength="10000"></textarea></label>
        </section>
        <section class="report-form-section report-time-section">
            <div class="step-section-heading"><span class="section-icon" data-icon="clock-3" aria-hidden="true"></span><div><h2>Arbeitszeiten</h2><small data-time-summary>0 Stunden erfasst</small></div><div class="step-section-actions"><button class="button button-light button-small" type="button" data-add-entry data-icon="plus">Stunden hinzufügen</button></div></div>
            <div data-entries></div>
        </section>
        <p class="field-error" data-error hidden></p>
    </form>

    <section class="card report-extra-section" aria-labelledby="report-attachments-heading">
        <div class="step-section-heading">
            <span class="section-icon" data-icon="image-plus" aria-hidden="true"></span>
            <div><h2 id="report-attachments-heading">Fotos und Anhänge</h2><small data-attachment-summary>Fotos, PDF- oder Textdateien bis 15 MB</small></div>
            <div class="step-section-actions" data-attachment-actions hidden>
                <label class="button button-light button-small file-button" data-icon="plus">Foto aufnehmen<input type="file" accept="image/*" capture="environment" data-attachment-input></label>
                <label class="button button-light button-small file-button" data-icon="file-up">Datei hinzufügen<input type="file" accept="image/*,application/pdf,text/plain,.heic,.heif" multiple data-attachment-input></label>
            </div>
        </div>
        <p class="field-error" data-attachment-error hidden></p>
        <div data-attachments aria-live="polite"></div>
    </section>

    <?php // Materialbedarf gehört zur Beschaffung: ohne Modul nur vorhandene Anforderungen lesend (sonst ausgeblendet). ?>
    <section class="card report-extra-section" aria-labelledby="report-material-heading" data-material-section<?= $moduleEnabled('procurement') ? '' : ' data-material-readonly hidden' ?>>
        <div class="step-section-heading">
            <span class="section-icon" data-icon="package" aria-hidden="true"></span>
            <div><h2 id="report-material-heading">Materialbedarf</h2><small><?= $moduleEnabled('procurement') ? 'Benötigtes Material an das Büro melden; wird sofort und unabhängig vom Bericht gespeichert.' : 'Beschaffung ist deaktiviert – vorhandene Anforderungen nur lesend.' ?></small></div>
            <?php if ($moduleEnabled('procurement')): ?><div class="step-section-actions"><button class="button button-light button-small" type="button" data-add-material data-icon="plus">Material anfordern</button></div><?php endif; ?>
        </div>
        <div data-material-requests></div>
    </section>

    <section class="card report-extra-section" data-lifecycle hidden aria-labelledby="report-lifecycle-heading">
        <div class="step-section-heading"><span class="section-icon" data-icon="history" aria-hidden="true"></span><div><h2 id="report-lifecycle-heading">Verlauf und archivierte Fassungen</h2></div></div>
        <div data-lifecycle-content></div>
    </section>
</div>
<script src="/assets/material-requests.js?v=<?= $escape((string)filemtime(dirname(__DIR__,2).'/public/assets/material-requests.js')) ?>" defer></script>
<script src="/assets/daily-report-detail.js?v=<?= $escape((string)filemtime(dirname(__DIR__,2).'/public/assets/daily-report-detail.js')) ?>" defer></script>
