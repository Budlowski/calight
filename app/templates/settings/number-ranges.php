<?php $title = 'Nummernkreise'; $contentClass = 'content-wide'; ?>
<div class="admin-shell">
<?php $adminArea = 'settings'; $adminActive = 'number-ranges'; require __DIR__ . '/../partials/admin-nav.php'; ?>
<div class="admin-content">
<div id="number-range-app" class="overview-page number-range-page" data-csrf="<?= $escape($csrfToken) ?>">
    <div class="page-heading"><div><h1>Nummernkreise</h1><p class="muted">Formate und Zählerstände für künftige Geschäftsnummern verwalten. Bereits vergebene Nummern bleiben unverändert.</p></div></div>
    <div class="notice" data-message role="status" hidden></div>
    <div class="number-range-groups" data-groups><p class="muted">Nummernkreise werden geladen …</p></div>
</div>
</div>
</div>
<script src="/assets/number-ranges.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/number-ranges.js')) ?>" defer></script>
