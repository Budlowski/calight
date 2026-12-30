<?php
// Kontaktübersicht (Phase 4.2, Feinschliff 4.4.4): Reiter Alle/Kunden/Lieferanten; „Ohne Geschäftsrolle“
// und Kontaktart liegen in den erweiterten Filtern. Reiter nach Geschäftsrolle, zentrale Suche, Filter nach Buch, Art
// und Status. Die Liste lädt serverseitig seitenweise (list-view.js), nie die vCards.
$title = 'Kontakte';
$contentClass = 'content-wide';
$canWrite = \App\Http\Session::can('contacts.write');
$writableBooks = array_values(array_filter($books, static fn (array $book): bool => $book['canWrite']));
$tabs = ['' => 'Alle Kontakte', 'customer' => 'Kunden', 'supplier' => 'Lieferanten'];
?>
<div id="contacts-app" class="overview-page contacts-page" data-can-write="<?= $canWrite && $writableBooks !== [] ? '1' : '0' ?>" data-external-books="<?= array_filter($books, static fn (array $book): bool => ($book['kind'] ?? 'local') === 'carddav') !== [] ? '1' : '0' ?>">
    <div class="page-heading">
        <div><h1>Kontakte</h1></div>
        <?php if ($canWrite && $writableBooks !== []): ?>
            <a class="button" href="/contacts/new" data-icon="plus" data-new-contact><?= $escape(match ($_GET['role'] ?? '') { 'customer' => 'Kunde anlegen', 'supplier' => 'Lieferant anlegen', default => 'Kontakt anlegen' }) ?></a>
        <?php endif; ?>
    </div>
    <div id="contacts-message" class="notice" role="status" hidden></div>
    <nav class="tabs contact-role-tabs" aria-label="Geschäftsrolle">
        <?php foreach ($tabs as $key => $label): ?>
            <button class="tab-button" type="button" data-role-tab="<?= $escape($key) ?>"><?= $escape($label) ?></button>
        <?php endforeach; ?>
    </nav>
    <div class="overview-toolbar">
        <input id="contact-search" type="search" placeholder="Name, Nummer, E-Mail, Telefon, Ort oder Kategorie durchsuchen" aria-label="Kontakte durchsuchen">
        <select id="contact-role-filter" aria-label="Geschäftsrolle">
            <option value="">Alle</option><option value="customer">Kunden</option><option value="supplier">Lieferanten</option><option value="none">Ohne Geschäftsrolle</option>
        </select>
        <select id="contact-kind-filter" aria-label="Kontaktart">
            <option value="">Alle</option><option value="individual">Personen</option><option value="org">Organisationen</option>
        </select>
        <select id="contact-book-filter" aria-label="Kontaktbuch"<?= count($books) < 2 ? ' hidden' : '' ?>>
            <option value="">Alle Kontaktbücher</option>
            <?php foreach ($books as $book): ?><option value="<?= $escape($book['id']) ?>"><?= $escape($book['name']) ?></option><?php endforeach; ?>
        </select>
        <select id="contact-status-filter" aria-label="Status">
            <option value="">Aktive Kontakte</option><option value="archived">Archivierte Kontakte</option><option value="all">Aktive und archivierte</option>
        </select>
        <select id="contact-sort" aria-label="Sortierung"></select>
        <span class="management-result-count" id="contact-result-count"></span>
        <button class="button button-light" id="contact-reset" type="button" data-icon="refresh-cw">Zurücksetzen</button>
        <div class="view-switch" role="group" aria-label="Ansicht"><button class="icon-button" type="button" data-list-view="table" data-icon="list" title="Tabelle" aria-label="Tabellenansicht"></button><button class="icon-button" type="button" data-list-view="cards" data-icon="layout-grid" title="Karten" aria-label="Kartenansicht"></button></div>
    </div>
    <div id="contact-list" class="overview-results" aria-live="polite"></div>
</div>
<script src="/assets/contacts.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/contacts.js')) ?>" defer></script>
