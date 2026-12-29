<?php $title = 'Zeiterfassung'; $contentClass = 'content-wide'; ?>
<div id="time-tracking-app" class="overview-page time-tracking" data-csrf="<?= $escape($csrfToken) ?>">
    <div class="page-heading">
        <div>
            <h1>Zeiterfassung</h1>
            <p class="muted">Arbeitszeiten aus Rapporten, Tagesberichten und eigenen Zeitbuchungen.</p>
        </div>
    </div>
    <div class="notice" data-message role="status" hidden></div>
    <div class="time-toolbar">
        <div class="time-toolbar-views">
            <div class="segmented time-view-switch" role="group" aria-label="Kalenderansicht">
                <button type="button" data-view="day" aria-pressed="false">Tag</button>
                <button type="button" data-view="week" aria-pressed="false">Woche</button>
                <button type="button" data-view="month" aria-pressed="false">Monat</button>
            </div>
            <div class="segmented time-view-switch time-office-switch" role="group" aria-label="Büro" data-office-views hidden>
                <button type="button" data-view="report" aria-pressed="false">Auswertung</button>
                <button type="button" data-view="approvals" aria-pressed="false">Freigaben</button>
            </div>
        </div>
        <div class="time-period">
            <button class="time-step" type="button" data-step="-1" title="Vorheriger Zeitraum" aria-label="Vorheriger Zeitraum"><span aria-hidden="true">‹</span></button>
            <button class="time-step" type="button" data-step="1" title="Nächster Zeitraum" aria-label="Nächster Zeitraum"><span aria-hidden="true">›</span></button>
            <button class="time-period-label" type="button" data-period-label aria-live="polite" title="Datum wählen"></button><input class="time-date-picker" type="date" data-date-picker tabindex="-1" aria-label="Datum wählen">
            <button class="button button-light button-small" type="button" data-today>Heute</button>
        </div>
        <div class="time-toolbar-end">
            <label class="time-employee" data-employee-field hidden><span class="visually-hidden">Mitarbeiter</span><select data-employee></select></label>
            <button class="button" type="button" data-add-entry-global data-icon="plus" hidden>Zeit erfassen</button>
        </div>
    </div>
    <div data-content aria-live="polite"><p class="empty-state">Wird geladen …</p></div>
</div>
<script src="/assets/time-calendar.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/time-calendar.js')) ?>" defer></script>
<script src="/assets/time-tracking.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/time-tracking.js')) ?>" defer></script>
