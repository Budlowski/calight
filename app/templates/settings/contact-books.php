<?php
// Kontaktbücher (Einstellungen → Kontakte, nur Administratoren). Lokale Bücher anlegen, umbenennen,
// Büro-Recht festlegen, Standardbuch wählen und leere Bücher entfernen (archivieren).
$title = 'Kontaktbücher';
$contentClass = 'content-wide';
?>
<div class="admin-shell">
<?php $adminArea = 'settings'; $adminActive = 'contact-books'; require __DIR__ . '/../partials/admin-nav.php'; ?>
<div class="admin-content">
<div id="contact-books-app" class="overview-page" data-csrf="<?= $escape($csrfToken) ?>">
    <div class="page-heading">
        <div><h1>Kontaktbücher</h1><p class="muted">Administratoren sehen alle Bücher. Das Büro erhält Lese- oder Schreibrecht je Buch; Monteure greifen auf Kontakte nur über ihre Aufträge zu.</p></div>
        <button class="button" type="button" data-new-book data-icon="plus">Kontaktbuch anlegen</button>
    </div>
    <div class="notice" data-message role="status" hidden></div>
    <div class="table-wrap"><table class="contact-book-table">
        <thead><tr><th>Name</th><th>Art</th><th class="cell-count">Kontakte</th><th>Büro</th><th class="cell-actions">Aktionen</th></tr></thead>
        <tbody data-books><tr><td colspan="5" class="muted">Kontaktbücher werden geladen …</td></tr></tbody>
    </table></div>
</div>
</div>
</div>
<script src="/assets/contact-books.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/contact-books.js')) ?>" defer></script>
