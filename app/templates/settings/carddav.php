<?php
// CardDAV-Verbindungen (Einstellungen → Kontakte, nur Administratoren, Modul „CardDAV-Anbindung“):
// Verbindungen verwalten und prüfen, ermittelte Adressbücher einbinden (Phase 4.4.1/4.4.2).
$title = 'CardDAV-Verbindungen';
$contentClass = 'content-wide';
?>
<div class="admin-shell">
<?php $adminArea = 'settings'; $adminActive = 'carddav'; require __DIR__ . '/../partials/admin-nav.php'; ?>
<div class="admin-content">
<section id="carddav-app" class="overview-page carddav-section" data-csrf="<?= $escape($csrfToken) ?>" aria-labelledby="carddav-heading">
    <div class="page-heading">
        <div><h1 id="carddav-heading">CardDAV-Verbindungen</h1><p class="muted">Externe Adressbücher, z. B. Radicale oder Nextcloud. Eingebundene Adressbücher werden regelmäßig abgeglichen. Calight ändert Kontakte auf dem Server nur in Büchern mit Schreibfreigabe – direkt beim Speichern, mit Schutz vor parallelen Änderungen. Die eingebundenen Bücher erscheinen unter <a href="/settings/contact-books">Kontaktbücher</a>.</p></div>
        <button class="button" type="button" data-new-connection data-icon="plus">Verbindung hinzufügen</button>
    </div>
    <div class="notice notice-warning" data-dav-module hidden>Die CardDAV-Anbindung ist deaktiviert. Gespeicherte Verbindungen und abgeglichene Kontakte bleiben erhalten; es findet keine Kommunikation mit Servern statt. Aktivieren unter <a href="/settings/modules">Einstellungen → Module</a>.</div>
    <div class="notice notice-warning" data-dav-key hidden></div>
    <div class="notice" data-dav-message role="status" hidden></div>
    <div class="carddav-list" data-connections><p class="muted">Verbindungen werden geladen …</p></div>
</section>
</div>
</div>
<script src="/assets/carddav-connections.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/carddav-connections.js')) ?>" defer></script>
