<?php $title = 'Abrechnung'; $contentClass = 'content-wide'; ?>
<div id="billing-detail" class="record-detail-page billing-detail" data-id="<?= $escape($billingId) ?>" data-csrf="<?= $escape($csrfToken) ?>">
    <nav class="breadcrumb" aria-label="Brotkrümelnavigation">
        <ol>
            <li><a href="/billings">Abrechnungen</a></li>
            <li aria-current="page" data-current-crumb>Abrechnung</li>
        </ol>
    </nav>
    <section class="card order-header-card">
        <div class="page-heading order-detail-heading">
            <div class="order-heading-main">
                <span class="service-number" data-number>Abrechnung</span>
                <h1 data-title>Abrechnung wird geladen …</h1>
                <div class="document-status-line" data-status-line></div>
            </div>
            <div class="measurement-actions work-report-header-actions">
                <div class="order-detail-actions" data-actions></div>
                <span class="measurement-dirty-hint" data-dirty-hint hidden>Ungespeicherte Änderungen</span>
            </div>
        </div>
        <dl class="project-facts" data-facts></dl>
        <div class="billing-head-editor" data-head-editor hidden></div>
    </section>
    <div class="notice" data-message role="status" hidden></div>
    <section class="card form-stack" data-content-section>
        <div class="step-section-heading">
            <span class="section-icon" data-icon="badge-euro" aria-hidden="true"></span>
            <div><h2 data-content-heading>Positionen</h2><small data-content-hint></small></div>
            <div class="step-section-actions" data-content-actions></div>
        </div>
        <div data-content></div>
    </section>
    <section class="card form-stack" data-relations-section hidden>
        <div class="step-section-heading">
            <span class="section-icon" data-icon="link" aria-hidden="true"></span>
            <div><h2>Bezüge und Korrekturen</h2><small>Ursprung, Korrekturen, Storno, Ersatzrechnung und Leistungswirkung</small></div>
        </div>
        <div data-relations></div>
    </section>
    <section class="card form-stack" data-sources-section hidden>
        <div class="step-section-heading">
            <span class="section-icon" data-icon="clipboard-check" aria-hidden="true"></span>
            <div><h2>Leistungsnachweise</h2><small>Aufmaße, Rapporte und nachträglich zugeordnete Leistungen</small></div>
            <div class="step-section-actions" data-sources-actions></div>
        </div>
        <div data-sources></div>
    </section>
    <section class="card form-stack" data-files-section hidden>
        <div class="step-section-heading">
            <span class="section-icon" data-icon="file-text" aria-hidden="true"></span>
            <div><h2>Rechnungs-PDF</h2></div>
            <div class="step-section-actions" data-files-actions></div>
        </div>
        <div data-files></div>
    </section>
    <details class="card order-history-card" data-history-section>
        <summary class="section-heading"><h2><span class="section-icon" data-icon="history" aria-hidden="true"></span>Verlauf</h2></summary>
        <div class="order-status-history" data-history></div>
    </details>
</div>
<script src="/assets/billing-ui.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/billing-ui.js')) ?>" defer></script>
<script src="/assets/billing-corrections.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/billing-corrections.js')) ?>" defer></script>
<script src="/assets/services-model.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/services-model.js')) ?>" defer></script><script src="/assets/order-services.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/order-services.js')) ?>" defer></script>
<script src="/assets/billing-detail.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/billing-detail.js')) ?>" defer></script>
