<?php
// Objektübersicht (technisch „projects“): Stammdaten sowie Angebote und Aufträge beliebiger Kunden.
// Vorgänge erscheinen nur mit dem Leserecht des jeweiligen Moduls; keine verkaufsseitigen Werte.
$title = $project['name'];
$contentClass = 'content-wide';
$canWriteProject = \App\Http\Session::can('projects.write');
$canReadOffers = \App\Http\Session::can('offers.read');
$canWriteOffers = \App\Http\Session::can('offers.write');
$canReadOrders = \App\Http\Session::can('orders.read');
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

    <section class="card order-header-card">
        <div class="page-heading order-detail-heading">
            <div class="order-heading-main">
                <span class="service-number"><?= $escape($project['projectNumber'] ?: 'Ohne Objektnummer') ?></span>
                <h1><?= $escape($project['name']) ?></h1>
                <div class="document-status-line">
                    <span class="status-badge status-<?= $escape($project['status']) ?>"><?= $escape($statusLabels[$project['status']] ?? $project['status']) ?></span>
                    <?php if ($project['objectType'] !== null): ?><span class="status-badge"><?= $escape($typeLabels[$project['objectType']] ?? $project['objectType']) ?></span><?php endif; ?>
                </div>
            </div>
            <?php if ($canWriteProject): ?>
                <div class="order-detail-actions"><a class="button button-light" data-icon="square-pen" href="<?= $escape($projectUrl) ?>/edit">Bearbeiten</a></div>
            <?php endif; ?>
        </div>
        <dl class="project-facts">
            <div><dt>Objekttyp</dt><dd><?= $escape($project['objectType'] !== null ? ($typeLabels[$project['objectType']] ?? $project['objectType']) : '–') ?></dd></div>
            <div><dt>Objektadresse</dt><dd><?= $escape($siteAddress ?: '–') ?></dd></div>
            <div><dt>Vorgänge</dt><dd><?= $escape($project['offerCount'] . ' Angebote · ' . $project['orderCount'] . ' Aufträge') ?></dd></div>
        </dl>
        <?php if ($project['description']): ?><p class="order-description"><?= $escape($project['description']) ?></p><?php endif; ?>
        <?php if ($legacy !== null && ($legacy['customerName'] !== '' || $legacy['contactName'] !== '')): ?>
            <p class="muted">Vor der Umstellung auf Objekte zugeordnet:
                <?= $escape(implode(' · ', array_filter([
                    trim($legacy['customerNumber'] . ' ' . $legacy['customerName']),
                    $legacy['contactName'] !== '' ? 'Ansprechpartner ' . $legacy['contactName'] : '',
                ]))) ?>. Der Kundenbezug ergibt sich jetzt aus den Angeboten und Aufträgen.</p>
        <?php endif; ?>
    </section>

    <div class="notice" data-message role="status" hidden></div>

    <?php
    // Objektbezogene Ansprechpartner (Migration 0063): Hauptansprechpartner zuerst, direkt anrufbar.
    $contactStatusNotes = ['archived' => 'Kontakt archiviert', 'source_missing' => 'Externe Quelle fehlt'];
    $telHref = static fn (string $phone): string => 'tel:' . preg_replace('/[^0-9+]/', '', $phone);
    ?>
    <section class="card project-contacts-card" aria-labelledby="project-contacts-title">
        <div class="section-heading"><div><h2 id="project-contacts-title">Ansprechpartner</h2><span class="muted"><?= count($contacts) ?> Einträge</span></div></div>
        <?php if ($contacts === []): ?>
            <p class="empty-state">Noch keine Ansprechpartner zugeordnet.<?= $canWriteProject ? ' Zuordnen unter „Bearbeiten“.' : '' ?></p>
        <?php else: ?>
            <ul class="project-contact-list">
                <?php foreach ($contacts as $contact): ?>
                    <li class="project-contact-item<?= $contact['primary'] ? ' is-primary' : '' ?>">
                        <div class="project-contact-main">
                            <strong><?php if ($contact['canOpen']): ?><a href="/contacts/<?= $escape(rawurlencode($contact['contactId'])) ?>"><?= $escape($contact['name']) ?></a><?php else: ?><?= $escape($contact['name']) ?><?php endif; ?></strong>
                            <?php if ($contact['organization'] !== ''): ?><span class="muted">· <?= $escape($contact['organization']) ?></span><?php endif; ?>
                            <span class="status-badge"><?= $escape($contact['roleName']) ?></span>
                            <?php if ($contact['primary']): ?><span class="status-badge status-active">Hauptansprechpartner</span><?php endif; ?>
                            <?php if (isset($contactStatusNotes[$contact['contactStatus']])): ?><span class="status-badge status-archived"><?= $escape($contactStatusNotes[$contact['contactStatus']]) ?></span><?php endif; ?>
                            <?php if ($contact['note'] !== ''): ?><p class="muted project-contact-note"><?= $escape($contact['note']) ?></p><?php endif; ?>
                        </div>
                        <div class="order-contact-links">
                            <?php foreach (array_unique(array_filter([$contact['mobile'], $contact['phone']])) as $phone): ?><a href="<?= $escape($telHref($phone)) ?>" data-icon="phone"><?= $escape($phone) ?></a><?php endforeach; ?>
                            <?php if ($contact['email'] !== ''): ?><a href="mailto:<?= $escape($contact['email']) ?>" data-icon="mail"><?= $escape($contact['email']) ?></a><?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <?php if ($canReadOffers): ?>
        <section class="card">
            <div class="section-heading">
                <div><h2>Angebote</h2><span class="muted"><?= count($offers) ?> Einträge</span></div>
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
                            <span aria-hidden="true"></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($canReadOrders): ?>
        <section class="card">
            <div class="section-heading">
                <div><h2>Aufträge</h2><span class="muted"><?= count($orders) ?> Einträge</span></div>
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
                            <span aria-hidden="true"></span>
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
<?php $documentTarget = ['project', (string) $project['id']]; $documentWritePermission = 'projects.write'; require dirname(__DIR__) . '/partials/document-section.php'; ?>
</div>
<script src="/assets/project-detail.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/project-detail.js')) ?>" defer></script>
