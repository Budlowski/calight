<?php
// Objektübersicht (technisch „objects“): Stammdaten sowie Angebote und Aufträge beliebiger Kunden.
// Vorgänge erscheinen nur mit dem Leserecht des jeweiligen Moduls; keine verkaufsseitigen Werte.
$title = $object['name'];
$contentClass = 'content-wide';
$canWriteObject = \App\Http\Session::can('objects.write');
$canReadOffers = \App\Http\Session::can('offers.read');
$canWriteOffers = \App\Http\Session::can('offers.write');
$canReadOrders = \App\Http\Session::can('orders.read');
$canWriteOrders = $canReadOrders && \App\Http\Session::can('orders.write');
$statusLabels = \App\Application\ObjectService::STATUS_LABELS;
$typeLabels = \App\Application\ObjectService::OBJECT_TYPE_LABELS;
$offerStatusLabels = ['draft' => 'Entwurf', 'submitted' => 'Abgegeben', 'commissioned' => 'Angenommen', 'rejected' => 'Abgelehnt', 'discarded' => 'Verworfen'];
$orderStatusLabels = \App\Application\OrderWorkRules::STATUS_LABELS;
$siteParts = array_filter([
    trim($object['siteStreet'] . ' ' . $object['siteHouseNumber']),
    trim($object['sitePostalCode'] . ' ' . $object['siteCity']),
    $object['siteCountry'],
]);
$siteAddress = $siteParts !== [] ? implode(', ', $siteParts) : $object['legacySiteAddress'];
$objectUrl = '/objects/' . rawurlencode($object['id']);
$isActive = $object['status'] === 'active';
$customerLabel = static fn (array $item): string => trim(($item['customerNumber'] ?? '') . ' · ' . ($item['customerName'] ?? ''), ' ·') ?: 'Kunde unbekannt';
$legacy = $object['legacyCustomer'];
?>
<div id="object-detail" class="record-detail-page" data-object-id="<?= $escape($object['id']) ?>" data-csrf="<?= $escape($csrfToken) ?>">
    <nav class="breadcrumb" aria-label="Brotkrümelnavigation">
        <ol>
            <li><a href="/objects">Objekte</a></li>
            <li aria-current="page"><?= $escape($object['name']) ?></li>
        </ol>
    </nav>

    <?php
    // Objektkopf: Nummer, Bezeichnung, Status und Objekttyp als Badges, Adresse mit Karte und Kopieren.
    $mapUrl = $siteAddress ? 'https://www.openstreetmap.org/search?query=' . rawurlencode($siteAddress) : '';
    $description = (string) ($object['description'] ?? '');
    // Lange Beschreibungen (auch übernommene Migrationstexte) vollständig, aber einklappbar.
    $longDescription = mb_strlen($description) > 320 || substr_count($description, "\n") >= 4;
    ?>
    <section class="card object-header-card">
        <div class="object-header">
            <div class="object-header-main">
                <span class="service-number"><?= $escape($object['objectNumber'] ?: 'Ohne Objektnummer') ?></span>
                <h1><?= $escape($object['name']) ?></h1>
                <div class="document-status-line">
                    <span class="status-badge status-<?= $escape($object['status']) ?>"><?= $escape($statusLabels[$object['status']] ?? $object['status']) ?></span>
                    <?php if ($object['objectType'] !== null): ?><span class="status-badge"><?= $escape($typeLabels[$object['objectType']] ?? $object['objectType']) ?></span><?php endif; ?>
                </div>
            </div>
            <?php if ($canWriteObject): ?>
                <a class="button button-light" data-icon="square-pen" href="<?= $escape($objectUrl) ?>/edit">Bearbeiten</a>
            <?php endif; ?>
        </div>
        <?php if ($siteAddress): ?>
            <p class="object-address"><span data-icon="map-pin"><?= $escape($siteAddress) ?></span>
                <a class="icon-button contact-copy" href="<?= $escape($mapUrl) ?>" target="_blank" rel="noopener noreferrer" data-icon="map" title="In Karte öffnen" aria-label="Objektadresse in Karte öffnen"></a>
                <button class="icon-button contact-copy" type="button" data-icon="copy" data-copy="<?= $escape($siteAddress) ?>" title="Objektadresse kopieren" aria-label="Objektadresse kopieren"></button></p>
        <?php else: ?>
            <p class="object-address muted">Keine Objektadresse hinterlegt.</p>
        <?php endif; ?>
        <?php if ($description !== '' && $longDescription): ?>
            <details class="object-description">
                <summary><span class="object-description-preview"><?= $escape(mb_substr(preg_replace('/\s+/', ' ', $description), 0, 240)) ?> …</span><span class="object-description-toggle">Vollständig anzeigen</span></summary>
                <p><?= $escape($description) ?></p>
            </details>
        <?php elseif ($description !== ''): ?>
            <p class="object-description"><?= $escape($description) ?></p>
        <?php endif; ?>
        <?php if ($legacy !== null && ($legacy['customerName'] !== '' || $legacy['contactName'] !== '')): ?>
            <p class="muted object-legacy-note">Vor der Umstellung auf Objekte zugeordnet:
                <?= $escape(implode(' · ', array_filter([
                    trim($legacy['customerNumber'] . ' ' . $legacy['customerName']),
                    $legacy['contactName'] !== '' ? 'Ansprechpartner ' . $legacy['contactName'] : '',
                ]))) ?>. Der Kundenbezug ergibt sich jetzt aus den Angeboten und Aufträgen.</p>
        <?php endif; ?>
    </section>

    <div class="notice" data-message role="status" hidden></div>

    <?php
    // Objektbezogene Ansprechpartner (Migration 0063): je Kontakt eine Karte mit allen Rollen;
    // Hauptansprechpartner zuerst und hervorgehoben.
    $contactStatusNotes = ['archived' => 'Kontakt archiviert', 'source_missing' => 'Externe Quelle fehlt'];
    $contactCard = require dirname(__DIR__) . '/partials/contact-card.php';
    $people = [];
    foreach ($contacts as $contact) {
        $key = $contact['contactId'];
        $people[$key] ??= $contact + ['roles' => [], 'notes' => []];
        $people[$key]['roles'][] = $contact['roleName'];
        $people[$key]['primary'] = $people[$key]['primary'] || $contact['primary'];
        if ($contact['note'] !== '') $people[$key]['notes'][] = $contact['note'];
    }
    uasort($people, static fn (array $a, array $b): int => (int) $b['primary'] <=> (int) $a['primary']);
    ?>
    <section class="card object-section" aria-labelledby="object-contacts-title">
        <div class="section-heading"><h2 id="object-contacts-title"><span class="section-icon" data-icon="users" aria-hidden="true"></span>Ansprechpartner (<?= count($people) ?>)</h2></div>
        <?php if ($people === []): ?>
            <p class="empty-state">Noch keine Ansprechpartner zugeordnet.<?= $canWriteObject ? ' Zuordnen unter „Bearbeiten“.' : '' ?></p>
        <?php else: ?>
            <ul class="object-person-grid">
                <?php foreach ($people as $person): ?>
                    <?= $contactCard([...$person, 'phones' => [$person['mobile'], $person['phone']], 'notes' => $person['notes'],
                        'badges' => [...($person['primary'] ? [['Hauptansprechpartner', 'status-active']] : []),
                            ...array_map(static fn (string $role): array => [$role, 'object-role-badge'], array_values(array_unique($person['roles']))),
                            ...(isset($contactStatusNotes[$person['contactStatus']]) ? [[$contactStatusNotes[$person['contactStatus']], 'status-archived']] : [])]], $escape) ?>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <?php if ($canReadOffers): ?>
        <section class="card object-section">
            <div class="section-heading">
                <h2><span class="section-icon" data-icon="file-text" aria-hidden="true"></span>Angebote (<?= count($offers) ?>)</h2>
                <?php if ($canWriteOffers && $isActive): ?><button class="button" type="button" data-new-offer data-icon="plus">Angebot anlegen</button><?php endif; ?>
            </div>
            <?php if ($offers === []): ?>
                <p class="empty-state">Noch keine Angebote zu diesem Objekt.</p>
            <?php else: ?>
                <div class="offer-detail-list">
                    <?php foreach ($offers as $item):
                        $handover = $item['status'] === 'draft' ? null : ($item['handedOverOn'] ?? null); // tatsächliches Abgabedatum (Migration 0004)
                            $displayDate = $handover ?? $item['updatedAt'];
                        $isChangeOrder = ($item['documentType'] ?? 'offer') === 'change_order'; ?>
                        <div class="offer-detail-row">
                            <a class="offer-detail-main" href="/offers/<?= $escape(rawurlencode($item['id'])) ?>"><strong><?= $escape($item['title']) ?></strong><small><?= $escape($item['offerNumber'] ?: 'Entwurf ohne Nummer') ?><?= ($item['revision'] ?? 0) > 0 ? ' · Revision ' . $escape((string) $item['revision']) : '' ?> · Kunde <?= $escape($customerLabel(['customerName' => $item['customerName'], 'customerNumber' => null])) ?></small></a>
                            <span class="status-badge status-<?= $escape($item['status']) ?>"><?= $escape($offerStatusLabels[$item['status']] ?? $item['status']) ?></span>
                            <span><?= $isChangeOrder ? 'Nachtrag' : 'Angebot' ?></span>
                            <time datetime="<?= $escape($displayDate) ?>"><?= $escape((new DateTimeImmutable($displayDate))->format($handover !== null ? 'd.m.Y' : 'd.m.Y H:i')) ?></time>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($canReadOrders): ?>
        <section class="card object-section">
            <div class="section-heading">
                <h2><span class="section-icon" data-icon="clipboard-list" aria-hidden="true"></span>Aufträge (<?= count($orders) ?>)</h2>
                <?php if ($canWriteOrders && $isActive): ?><button class="button" type="button" data-new-order data-icon="plus">Regieauftrag anlegen</button><?php endif; ?>
            </div>
            <?php if ($orders === []): ?>
                <p class="empty-state">Noch keine Aufträge zu diesem Objekt.</p>
            <?php else: ?>
                <div class="offer-detail-list">
                    <?php foreach ($orders as $item): ?>
                        <div class="offer-detail-row">
                            <a class="offer-detail-main" href="/orders/<?= $escape(rawurlencode($item['id'])) ?>"><strong><?= $escape($item['title']) ?></strong><small><?= $escape($item['orderNumber']) ?> · Kunde <?= $escape($customerLabel($item)) ?></small></a>
                            <span class="status-badge status-<?= $escape($item['status']) ?>"><?= $escape($orderStatusLabels[$item['status']] ?? $item['status']) ?></span>
                            <span><?= $item['orderType'] === 'regie' ? 'Regie' : 'Angebot' ?></span>
                            <time datetime="<?= $escape($item['orderDate']) ?>"><?= $escape((new DateTimeImmutable($item['orderDate']))->format('d.m.Y')) ?></time>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($canWriteOffers && $isActive): ?>
        <template data-offer-template>
            <form class="form-stack" novalidate>
                <label>Kunde <span aria-hidden="true">*</span><select name="customerId" required><option value="">Kunde auswählen …</option></select></label>
                <label>Ansprechpartner (optional)<select name="contactPersonId" disabled><option value="">Kein Ansprechpartner</option></select></label>
                <label>Anschrift<select name="addressKey" disabled><option value="">Standardanschrift</option></select></label>
                <label>Bezeichnung <span aria-hidden="true">*</span><input name="title" maxlength="200" required></label>
                <p class="muted">Objekt: <?= $escape(trim(($object['objectNumber'] ?? '') . ' · ' . $object['name'], ' ·')) ?> · Die Angebotsnummer wird erst bei der Abgabe vergeben.</p>
                <p class="field-error" data-dialog-error hidden></p>
            </form>
        </template>
    <?php endif; ?>
    <?php if ($canWriteOrders && $isActive): ?>
        <template data-order-template>
            <form class="form-stack" novalidate>
                <label>Kunde <span aria-hidden="true">*</span><select name="customerId" required><option value="">Kunde auswählen …</option></select></label>
                <label>Ansprechpartner (optional)<select name="contactPersonId" disabled><option value="">Kein Ansprechpartner</option></select></label>
                <label>Bezeichnung <span aria-hidden="true">*</span><input name="title" maxlength="200" required></label>
                <label>Auftragsdatum <span aria-hidden="true">*</span><input name="orderDate" type="date" required value="<?= $escape(date('Y-m-d')) ?>"></label>
                <label>Beschreibung (optional)<textarea name="description" maxlength="5000" rows="3"></textarea></label>
                <p class="muted">Objekt: <?= $escape(trim(($object['objectNumber'] ?? '') . ' · ' . $object['name'], ' ·')) ?></p>
                <p class="field-error" data-dialog-error hidden></p>
            </form>
        </template>
    <?php endif; ?>
<?php $documentTarget = ['object', (string) $object['id']]; $documentWritePermission = 'objects.write'; require dirname(__DIR__) . '/partials/document-section.php'; ?>
</div>
<script src="/assets/object-detail.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/object-detail.js')) ?>" defer></script>
