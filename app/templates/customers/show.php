<?php
// Kundendetailansicht (schreibgeschützt, Aufbau wie die Objektübersicht). Bearbeitung unter /customers/{id}/edit.
// Angebote und Aufträge ausschließlich über ihren Kunden (nie über gemeinsam genutzte Objekte);
// Vorgänge nur mit dem Leserecht des jeweiligen Moduls und ohne verkaufsseitige Werte.
$title = $customer['displayName'];
$contentClass = 'content-wide';
$canWriteCustomer = \App\Http\Session::can('customers.write');
$canReadOffers = \App\Http\Session::can('offers.read');
$canReadOrders = \App\Http\Session::can('orders.read');
$offerStatusLabels = ['draft' => 'Entwurf', 'submitted' => 'Abgegeben', 'commissioned' => 'Angenommen', 'rejected' => 'Abgelehnt'];
$orderStatusLabels = ['open' => 'Offen', 'in_progress' => 'In Bearbeitung', 'completed' => 'Abgeschlossen', 'invoiced' => 'Abgerechnet'];
$addressTypeLabels = ['invoice' => 'Rechnungsadresse', 'site' => 'Baustelle', 'other' => 'Sonstige Adresse'];
$customerUrl = '/customers/' . rawurlencode($customer['id']);
$addressLine = static fn (array $row): string => implode(', ', array_filter([
    trim(($row['street'] ?? '') . ' ' . ($row['houseNumber'] ?? '')),
    trim(($row['postalCode'] ?? '') . ' ' . ($row['city'] ?? '')),
    ($row['country'] ?? '') !== 'Deutschland' ? ($row['country'] ?? '') : '',
]));
$mainAddress = $addressLine($customer);
$phoneHref = static fn (string $phone): string => 'tel:' . preg_replace('/[^0-9+]/', '', $phone);
$websiteHref = static fn (string $url): ?string => preg_match('#^https?://#i', $url) === 1 ? $url : null;
$objectLabel = static fn (array $item): string => trim(($item['projectNumber'] ?? '') . ' · ' . ($item['projectName'] ?? ''), ' ·');
?>
<div id="customer-detail" class="record-detail-page" data-customer-id="<?= $escape($customer['id']) ?>">
    <nav class="breadcrumb" aria-label="Brotkrümelnavigation">
        <ol>
            <li><a href="/customers">Kunden</a></li>
            <li aria-current="page"><?= $escape($customer['displayName']) ?></li>
        </ol>
    </nav>

    <section class="card order-header-card">
        <div class="page-heading order-detail-heading">
            <div class="order-heading-main">
                <span class="service-number"><?= $escape($customer['customerNumber'] ?: 'Ohne Kundennummer') ?></span>
                <h1><?= $escape($customer['displayName']) ?></h1>
                <div class="document-status-line">
                    <span class="status-badge"><?= $customer['customerType'] === 'company' ? 'Unternehmen' : 'Privatperson' ?></span>
                    <span class="status-badge status-<?= $customer['active'] ? 'active' : 'archived' ?>"><?= $customer['active'] ? 'Aktiv' : 'Archiviert' ?></span>
                </div>
            </div>
            <?php if ($canWriteCustomer): ?>
                <div class="order-detail-actions"><a class="button button-light" data-icon="square-pen" href="<?= $escape($customerUrl) ?>/edit">Bearbeiten</a></div>
            <?php endif; ?>
        </div>
        <dl class="project-facts">
            <div><dt>Hauptanschrift</dt><dd><?= $escape($mainAddress ?: '–') ?></dd></div>
            <div><dt>Telefon</dt><dd><?php if ($customer['phone'] !== ''): ?><a href="<?= $escape($phoneHref($customer['phone'])) ?>"><?= $escape($customer['phone']) ?></a><?php else: ?>–<?php endif; ?></dd></div>
            <div><dt>E-Mail</dt><dd><?php if ($customer['email'] !== ''): ?><a href="mailto:<?= $escape($customer['email']) ?>"><?= $escape($customer['email']) ?></a><?php else: ?>–<?php endif; ?></dd></div>
            <div><dt>Website</dt><dd><?php if ($customer['website'] !== '' && $websiteHref($customer['website']) !== null): ?><a href="<?= $escape($customer['website']) ?>" target="_blank" rel="noopener noreferrer"><?= $escape($customer['website']) ?></a><?php else: ?><?= $escape($customer['website'] ?: '–') ?><?php endif; ?></dd></div>
            <?php if ($customer['vatId'] !== ''): ?><div><dt>Umsatzsteuer-ID</dt><dd><?= $escape($customer['vatId']) ?></dd></div><?php endif; ?>
        </dl>
        <?php // Interne Notizen: Die Seite setzt customers.read voraus (wie der Editor); eine eigene Notizberechtigung gibt es nicht. ?>
        <?php if ($customer['notes'] !== ''): ?><p class="order-description" data-notes><strong>Interne Notizen:</strong> <?= $escape($customer['notes']) ?></p><?php endif; ?>
    </section>

    <section class="card">
        <div class="section-heading">
            <div><h2>Ansprechpartner</h2><span class="muted"><?= count($customer['contacts']) ?> Einträge</span></div>
        </div>
        <?php if ($customer['contacts'] === []): ?>
            <p class="empty-state">Noch keine Ansprechpartner hinterlegt.</p>
        <?php else: ?>
            <dl class="project-facts">
                <?php foreach ($customer['contacts'] as $contact):
                    $name = trim(implode(' ', array_filter([$contact['salutation'] ?? '', $contact['firstName'] ?? '', $contact['lastName'] ?? '']))); ?>
                    <div data-contact>
                        <dt><?= $escape(($contact['function'] ?? '') ?: 'Ansprechpartner') ?></dt>
                        <dd><?= $escape($name ?: '–') ?>
                            <?php if (($contact['email'] ?? '') !== ''): ?><small><a href="mailto:<?= $escape($contact['email']) ?>"><?= $escape($contact['email']) ?></a></small><?php endif; ?>
                            <?php if (($contact['phone'] ?? '') !== ''): ?><small>Telefon <a href="<?= $escape($phoneHref($contact['phone'])) ?>"><?= $escape($contact['phone']) ?></a></small><?php endif; ?>
                            <?php if (($contact['mobile'] ?? '') !== ''): ?><small>Mobil <a href="<?= $escape($phoneHref($contact['mobile'])) ?>"><?= $escape($contact['mobile']) ?></a></small><?php endif; ?>
                        </dd>
                    </div>
                <?php endforeach; ?>
            </dl>
        <?php endif; ?>
    </section>

    <section class="card">
        <div class="section-heading">
            <div><h2>Weitere Adressen</h2><span class="muted"><?= count($customer['addresses']) ?> Einträge</span></div>
        </div>
        <?php if ($customer['addresses'] === []): ?>
            <p class="empty-state">Keine weiteren Adressen hinterlegt.</p>
        <?php else: ?>
            <dl class="project-facts">
                <?php foreach ($customer['addresses'] as $address): ?>
                    <div data-address>
                        <dt><?= $escape(trim(($addressTypeLabels[$address['addressType']] ?? 'Adresse') . (($address['label'] ?? '') !== '' ? ' · ' . $address['label'] : ''))) ?></dt>
                        <dd><?= $escape($addressLine($address) ?: '–') ?></dd>
                    </div>
                <?php endforeach; ?>
            </dl>
        <?php endif; ?>
    </section>

    <?php if ($canReadOffers): ?>
        <section class="card">
            <div class="section-heading">
                <div><h2>Angebote</h2><span class="muted"><?= count($offers) ?> Einträge</span></div>
            </div>
            <?php if ($offers === []): ?>
                <p class="empty-state">Noch keine Angebote für diesen Kunden.</p>
            <?php else: ?>
                <div class="offer-detail-list">
                    <?php foreach ($offers as $item):
                        $displayDate = $item['status'] === 'draft' || empty($item['submittedAt']) ? $item['updatedAt'] : $item['submittedAt'];
                        $isChangeOrder = ($item['documentType'] ?? 'offer') === 'change_order';
                        $object = $objectLabel($item); ?>
                        <div class="offer-detail-row">
                            <a class="offer-detail-main" href="/offers/<?= $escape(rawurlencode($item['id'])) ?>"><strong><?= $escape($item['title']) ?></strong><small><?= $escape($item['offerNumber'] ?: 'Entwurf ohne Nummer') ?><?= ($item['revision'] ?? 0) > 0 ? ' · Revision ' . $escape((string) $item['revision']) : '' ?><?= $object !== '' ? ' · Objekt ' . $escape($object) : '' ?></small></a>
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
                <p class="empty-state">Noch keine Aufträge für diesen Kunden.</p>
            <?php else: ?>
                <div class="offer-detail-list">
                    <?php foreach ($orders as $item): $object = $objectLabel($item); ?>
                        <div class="offer-detail-row">
                            <a class="offer-detail-main" href="/orders/<?= $escape(rawurlencode($item['id'])) ?>"><strong><?= $escape($item['title']) ?></strong><small><?= $escape($item['orderNumber']) ?><?= $object !== '' ? ' · Objekt ' . $escape($object) : '' ?></small></a>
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
<?php $documentTarget = ['customer', (string) $customer['id']]; $documentWritePermission = 'customers.write'; $documentContacts = array_map(static fn (array $contact): array => ['id' => $contact['id'], 'name' => trim(($contact['firstName'] ?? '') . ' ' . ($contact['lastName'] ?? ''))], $customer['contacts'] ?? []); require dirname(__DIR__) . '/partials/document-section.php'; ?>
</div>
