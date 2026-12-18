<?php
// Objektübersicht (technisch „projects“): Stammdaten sowie Angebote und Aufträge beliebiger Kunden.
// Vorgänge erscheinen nur mit dem Leserecht des jeweiligen Moduls; keine verkaufsseitigen Werte.
$title = $project['name'];
$contentClass = 'content-wide';
$canWriteProject = \App\Http\Session::can('projects.write');
$canReadOffers = \App\Http\Session::can('offers.read');
$canWriteOffers = \App\Http\Session::can('offers.write');
$canReadOrders = \App\Http\Session::can('orders.read');
$canWriteOrders = $canReadOrders && \App\Http\Session::can('orders.write');
$statusLabels = \App\Application\CustomerProjectService::STATUS_LABELS;
$typeLabels = \App\Application\CustomerProjectService::OBJECT_TYPE_LABELS;
$offerStatusLabels = ['draft' => 'Entwurf', 'submitted' => 'Abgegeben', 'commissioned' => 'Angenommen', 'rejected' => 'Abgelehnt'];
$orderStatusLabels = ['open' => 'Offen', 'in_progress' => 'In Bearbeitung', 'completed' => 'Abgeschlossen', 'invoiced' => 'Abgerechnet'];
$siteParts = array_filter([
    trim($project['siteStreet'] . ' ' . $project['siteHouseNumber']),
    trim($project['sitePostalCode'] . ' ' . $project['siteCity']),
    $project['siteCountry'],
]);
$siteAddress = $siteParts !== [] ? implode(', ', $siteParts) : $project['legacySiteAddress'];
$projectUrl = '/projects/' . rawurlencode($project['id']);
$isActive = $project['status'] === 'active';
$customerLabel = static fn (array $item): string => trim(($item['customerNumber'] ?? '') . ' · ' . ($item['customerName'] ?? ''), ' ·') ?: 'Kunde unbekannt';
$legacy = $project['legacyCustomer'];
?>
<div id="project-detail" class="record-detail-page" data-project-id="<?= $escape($project['id']) ?>" data-csrf="<?= $escape($csrfToken) ?>">
    <nav class="breadcrumb" aria-label="Brotkrümelnavigation">
        <ol>
            <li><a href="/projects">Objekte</a></li>
            <li aria-current="page"><?= $escape($project['name']) ?></li>
        </ol>
    </nav>

    <?php
    // Objektkopf: Nummer, Bezeichnung, Status und Objekttyp als Badges, Adresse mit Karte und Kopieren.
    $mapUrl = $siteAddress ? 'https://www.openstreetmap.org/search?query=' . rawurlencode($siteAddress) : '';
    $description = (string) ($project['description'] ?? '');
    // Lange Beschreibungen (auch übernommene Migrationstexte) vollständig, aber einklappbar.
    $longDescription = mb_strlen($description) > 320 || substr_count($description, "\n") >= 4;
    ?>
    <section class="card project-header-card">
        <div class="project-header">
            <div class="project-header-main">
                <span class="service-number"><?= $escape($project['projectNumber'] ?: 'Ohne Objektnummer') ?></span>
                <h1><?= $escape($project['name']) ?></h1>
                <div class="document-status-line">
                    <span class="status-badge status-<?= $escape($project['status']) ?>"><?= $escape($statusLabels[$project['status']] ?? $project['status']) ?></span>
                    <?php if ($project['objectType'] !== null): ?><span class="status-badge"><?= $escape($typeLabels[$project['objectType']] ?? $project['objectType']) ?></span><?php endif; ?>
                </div>
            </div>
            <?php if ($canWriteProject): ?>
                <a class="button button-light" data-icon="square-pen" href="<?= $escape($projectUrl) ?>/edit">Bearbeiten</a>
            <?php endif; ?>
        </div>
        <?php if ($siteAddress): ?>
            <p class="project-address"><span data-icon="map-pin"><?= $escape($siteAddress) ?></span>
                <a class="icon-button contact-copy" href="<?= $escape($mapUrl) ?>" target="_blank" rel="noopener noreferrer" data-icon="map" title="In Karte öffnen" aria-label="Objektadresse in Karte öffnen"></a>
                <button class="icon-button contact-copy" type="button" data-icon="copy" data-copy="<?= $escape($siteAddress) ?>" title="Objektadresse kopieren" aria-label="Objektadresse kopieren"></button></p>
        <?php else: ?>
            <p class="project-address muted">Keine Objektadresse hinterlegt.</p>
        <?php endif; ?>
        <?php if ($description !== '' && $longDescription): ?>
            <details class="project-description">
                <summary><span class="project-description-preview"><?= $escape(mb_substr(preg_replace('/\s+/', ' ', $description), 0, 240)) ?> …</span><span class="project-description-toggle">Vollständig anzeigen</span></summary>
                <p><?= $escape($description) ?></p>
            </details>
        <?php elseif ($description !== ''): ?>
            <p class="project-description"><?= $escape($description) ?></p>
        <?php endif; ?>
        <?php if ($legacy !== null && ($legacy['customerName'] !== '' || $legacy['contactName'] !== '')): ?>
            <p class="muted project-legacy-note">Vor der Umstellung auf Objekte zugeordnet:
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
    $telHref = static fn (string $phone): string => 'tel:' . preg_replace('/[^0-9+]/', '', $phone);
    $copy = static fn (string $value, string $label): string => '<button class="icon-button contact-copy" type="button" data-icon="copy" data-copy="'
        . $escape($value) . '" title="' . $escape($label) . ' kopieren" aria-label="' . $escape($label) . ' kopieren"></button>';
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
    <section class="card project-section" aria-labelledby="project-contacts-title">
        <div class="section-heading"><h2 id="project-contacts-title"><span class="section-icon" data-icon="users" aria-hidden="true"></span>Ansprechpartner (<?= count($people) ?>)</h2></div>
        <?php if ($people === []): ?>
            <p class="empty-state">Noch keine Ansprechpartner zugeordnet.<?= $canWriteProject ? ' Zuordnen unter „Bearbeiten“.' : '' ?></p>
        <?php else: ?>
            <ul class="project-person-grid">
                <?php foreach ($people as $person): ?>
                    <li class="project-person<?= $person['primary'] ? ' is-primary' : '' ?>">
                        <?php if ($person['canOpen'] && ($person['hasPhoto'] ?? false)): ?>
                            <img class="contact-avatar" src="/api/contacts/<?= $escape(rawurlencode($person['contactId'])) ?>/photo" alt="" loading="lazy" width="36" height="36">
                        <?php else: ?>
                            <span class="contact-avatar" aria-hidden="true"><?= $escape(\App\Domain\Contact\VCardDocument::initials($person['name'])) ?></span>
                        <?php endif; ?>
                        <div class="project-person-body">
                            <div class="project-person-name">
                                <strong><?php if ($person['canOpen']): ?><a href="/contacts/<?= $escape(rawurlencode($person['contactId'])) ?>"><?= $escape($person['name']) ?></a><?php else: ?><?= $escape($person['name']) ?><?php endif; ?></strong>
                                <?php if ($person['organization'] !== ''): ?><span class="muted"><?= $escape($person['organization']) ?></span><?php endif; ?>
                            </div>
                            <div class="project-person-roles">
                                <?php if ($person['primary']): ?><span class="status-badge status-active">Hauptansprechpartner</span><?php endif; ?>
                                <?php foreach (array_unique($person['roles']) as $role): ?><span class="status-badge project-role-badge"><?= $escape($role) ?></span><?php endforeach; ?>
                                <?php if (isset($contactStatusNotes[$person['contactStatus']])): ?><span class="status-badge status-archived"><?= $escape($contactStatusNotes[$person['contactStatus']]) ?></span><?php endif; ?>
                            </div>
                            <?php if ($person['mobile'] !== '' || $person['phone'] !== '' || $person['email'] !== ''): ?>
                                <ul class="project-person-communication">
                                    <?php foreach (array_unique(array_filter([$person['mobile'], $person['phone']])) as $phone): ?>
                                        <li><a href="<?= $escape($telHref($phone)) ?>" data-icon="phone"><?= $escape($phone) ?></a><?= $copy($phone, 'Telefonnummer') ?></li>
                                    <?php endforeach; ?>
                                    <?php if ($person['email'] !== ''): ?><li><a href="mailto:<?= $escape($person['email']) ?>" data-icon="mail"><?= $escape($person['email']) ?></a><?= $copy($person['email'], 'E-Mail-Adresse') ?></li><?php endif; ?>
                                </ul>
                            <?php endif; ?>
                            <?php foreach (array_unique($person['notes']) as $note): ?><p class="muted project-contact-note"><?= $escape($note) ?></p><?php endforeach; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <?php if ($canReadOffers): ?>
        <section class="card project-section">
            <div class="section-heading">
                <h2><span class="section-icon" data-icon="file-text" aria-hidden="true"></span>Angebote (<?= count($offers) ?>)</h2>
                <?php if ($canWriteOffers && $isActive): ?><button class="button" type="button" data-new-offer data-icon="plus">Angebot anlegen</button><?php endif; ?>
            </div>
            <?php if ($offers === []): ?>
                <p class="empty-state">Noch keine Angebote zu diesem Objekt.</p>
            <?php else: ?>
                <div class="offer-detail-list">
                    <?php foreach ($offers as $item):
                        $displayDate = $item['status'] === 'draft' || empty($item['submittedAt']) ? $item['updatedAt'] : $item['submittedAt'];
                        $isChangeOrder = ($item['documentType'] ?? 'offer') === 'change_order'; ?>
                        <div class="offer-detail-row">
                            <a class="offer-detail-main" href="/offers/<?= $escape(rawurlencode($item['id'])) ?>"><strong><?= $escape($item['title']) ?></strong><small><?= $escape($item['offerNumber'] ?: 'Entwurf ohne Nummer') ?><?= ($item['revision'] ?? 0) > 0 ? ' · Revision ' . $escape((string) $item['revision']) : '' ?> · Kunde <?= $escape($customerLabel(['customerName' => $item['customerName'], 'customerNumber' => null])) ?></small></a>
                            <span class="status-badge status-<?= $escape($item['status']) ?>"><?= $escape($offerStatusLabels[$item['status']] ?? $item['status']) ?></span>
                            <span><?= $isChangeOrder ? 'Nachtrag' : 'Angebot' ?></span>
                            <time datetime="<?= $escape($displayDate) ?>"><?= $escape((new DateTimeImmutable($displayDate))->format('d.m.Y H:i')) ?></time>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($canReadOrders): ?>
        <section class="card project-section">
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
                <p class="muted">Objekt: <?= $escape(trim(($project['projectNumber'] ?? '') . ' · ' . $project['name'], ' ·')) ?> · Die Angebotsnummer wird erst bei der Abgabe vergeben.</p>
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
                <p class="muted">Objekt: <?= $escape(trim(($project['projectNumber'] ?? '') . ' · ' . $project['name'], ' ·')) ?></p>
                <p class="field-error" data-dialog-error hidden></p>
            </form>
        </template>
    <?php endif; ?>
<?php $documentTarget = ['project', (string) $project['id']]; $documentWritePermission = 'projects.write'; require dirname(__DIR__) . '/partials/document-section.php'; ?>
</div>
<script src="/assets/project-detail.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/project-detail.js')) ?>" defer></script>
