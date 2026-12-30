<?php
// Kontaktdetail (Phase 4.2): Lesemodus mit Reitern, Bearbeitung auf eigener Seite (/contacts/{id}/edit).
// Rollen- und Beziehungsaktionen öffnen Dialoge (contact-detail.js); jede Aktion prüft der Server erneut.
// Vorgänge nur mit dem Leserecht des jeweiligen Moduls und ohne verkaufsseitige Werte.
use App\Http\Session;

$card = $contact['card'];
// Anschriften nur mit Land (Standard „Deutschland“ der bisherigen Kundenanlage) gelten in der Anzeige als leer.
$card['addresses'] = array_values(array_filter($card['addresses'], static fn (array $a): bool => trim(($a['extension'] ?? '') . $a['street'] . $a['house_number'] . $a['postal_code'] . $a['city']) !== ''));
$title = $contact['displayName'];
$contentClass = 'content-wide';
$permissions = $contact['permissions'];
$archived = $contact['status'] === 'archived';
$contactUrl = '/contacts/' . rawurlencode($contact['id']);
$customer = $contact['customer'];
$supplier = $contact['supplier'];
$isOrg = $contact['kind'] === 'org';
// Kommunikationsdaten zentral aus VCardDocument::communication(): Dubletten zusammengefasst, bevorzugte zuerst.
$extraLabels = ['car' => 'Auto', 'pager' => 'Pager', 'video' => 'Video', 'text' => 'SMS'];
$communication = $contact['communication'];
// Einheitliche Typbezeichnungen wie im Editor (z. B. TYPE=WORK,CELL → „Geschäftlich mobil“).
$valueLabel = static function (array $item, string $fallback) use ($extraLabels): string {
    if ($item['label'] !== '') {
        return $item['label'];
    }
    $type = \App\Domain\Contact\VCardDocument::phoneType($item['types']);
    $parts = $type !== 'other' ? [\App\Domain\Contact\VCardDocument::TYPE_LABELS[$type]] : [];
    foreach ($item['types'] as $t) {
        if (isset($extraLabels[$t])) {
            $parts[] = $extraLabels[$t];
        }
    }
    return $parts !== [] ? implode(' / ', $parts) : $fallback;
};
$purposes = ['work' => 'Geschäftlich', 'home' => 'Privat', 'billing' => 'Rechnungsadresse', 'invoice' => 'Rechnungsadresse', 'delivery' => 'Lieferadresse', 'site' => 'Baustelle', 'other' => 'Sonstige Adresse'];
$offerStatusLabels = ['draft' => 'Entwurf', 'submitted' => 'Abgegeben', 'commissioned' => 'Angenommen', 'rejected' => 'Abgelehnt', 'discarded' => 'Verworfen'];
$orderStatusLabels = \App\Application\OrderWorkRules::STATUS_LABELS;
$telHref = static fn (string $phone): string => 'tel:' . preg_replace('/[^0-9+]/', '', $phone);
$websiteHref = static fn (string $url): ?string => preg_match('#^https?://#i', $url) === 1 ? $url : (preg_match('#^[\w.-]+\.[a-z]{2,}(/.*)?$#i', $url) === 1 ? 'https://' . $url : null);
$addressLine = static fn (array $a): string => implode(', ', array_filter([
    $a['extension'] ?? '', trim($a['street'] . ' ' . $a['house_number']), trim($a['postal_code'] . ' ' . $a['city']), $a['country'] !== 'Deutschland' ? $a['country'] : '',
]));
$mapHref = static fn (array $a): string => 'https://www.openstreetmap.org/search?query=' . rawurlencode(implode(', ', array_filter([
    trim($a['street'] . ' ' . $a['house_number']), trim($a['postal_code'] . ' ' . $a['city']), $a['country'],
])));
$mainPhone = null;
foreach ($communication['phones'] as $phone) { if (!$phone['fax']) { $mainPhone = $phone; break; } }
$mainEmail = $communication['emails'][0] ?? null;
$mainAddress = $card['addresses'][0] ?? null;
foreach ($card['addresses'] as $address) { if ($address['main']) { $mainAddress = $address; break; } }
$copyButton = static fn (string $value, string $label): string => '<button class="icon-button contact-copy" type="button" data-icon="copy" data-copy="'
    . $escape($value) . '" title="' . $escape($label) . ' kopieren" aria-label="' . $escape($label) . ' kopieren"></button>';
// Personen: „Funktion, Abteilung bei Organisation“ – nur vorhandene Teile.
$department = (string) ($card['department'] ?? '');
$personLine = $isOrg ? '' : trim(implode(', ', array_filter([$card['title'], $department], static fn (string $v): bool => $v !== ''))
    . ($card['organization'] !== '' ? ' bei ' . $card['organization'] : ''));
$roleState = static fn (?array $role): string => $role === null ? 'none' : $role['state'];
$roleBadge = static function (string $label, ?array $role) use ($escape): string {
    if ($role === null) {
        return '';
    }
    $ended = $role['state'] !== 'active';
    return '<span class="status-badge contact-role-badge' . ($ended ? ' is-ended' : '') . '">' . $escape($label . ($role['number'] ? ' ' . $role['number'] : '') . ($ended ? ' · beendet' : '')) . '</span>';
};
$activeRelations = array_values(array_filter($contact['relations'], static fn (array $r): bool => $r['endedAt'] === null));
$endedRelations = array_values(array_filter($contact['relations'], static fn (array $r): bool => $r['endedAt'] !== null));
$persons = array_values(array_filter($activeRelations, static fn (array $r): bool => $r['direction'] === 'contact_person'));
$memberships = array_values(array_filter($activeRelations, static fn (array $r): bool => $r['direction'] === 'contact_person_for'));
$canReadOffers = Session::can('offers.read');
$canReadOrders = Session::can('orders.read');
$canReadPurchases = Session::can('purchases.read');
$asContactPerson ??= ['offers' => [], 'orders' => [], 'purchaseOrders' => []];
$personProcessCount = count($asContactPerson['offers']) + count($asContactPerson['orders']) + count($asContactPerson['purchaseOrders']);
$processCount = count($offers) + count($orders) + $purchaseOrderTotal + $personProcessCount;
// Schnellanlage (Phase 4.4.4): nur mit Schreibrecht, aktivem Modul und aktiver Rolle; die Übersicht
// öffnet ihren Anlegedialog mit vorausgewähltem Partner, der Server prüft erneut.
$quickParams = static fn (array $role): string => http_build_query(['new' => '1', 'partner' => $role['id'],
    'partner_label' => ($role['number'] ? $role['number'] . ' · ' : '') . $contact['displayName']]);
$quickCreate = [];
if ($customer !== null && $roleState($customer) === 'active' && !$archived) {
    if (Session::can('offers.write')) { $quickCreate[] = ['/offers?' . $quickParams($customer), 'file-text', 'Angebot anlegen']; }
    if (Session::can('orders.write')) { $quickCreate[] = ['/orders?' . $quickParams($customer), 'folder-kanban', 'Regieauftrag anlegen']; }
}
if ($supplier !== null && $roleState($supplier) === 'active' && !$archived && Session::can('purchases.write') && $moduleEnabled('procurement')) {
    $quickCreate[] = ['/purchase-orders?' . $quickParams($supplier), 'shopping-cart', 'Bestellung anlegen'];
}
// Ansprechpartner ohne eigene Rolle (Phase 4.5): Bei genau einer aktiven Organisation mit aktiver Rolle
// werden Organisation und Ansprechpartner vorausgewählt; bei mehreren keine Vermutung.
$memberPartner = static function (string $type) use ($memberships): ?array {
    $candidates = array_values(array_filter($memberships, static fn (array $r): bool => $r['other']['status'] === 'active'
        && ($r['other'][$type]['state'] ?? null) === 'active'));
    return count($candidates) === 1 ? $candidates[0]['other'] : null;
};
$memberParams = static fn (array $organization, string $type): string => http_build_query(['new' => '1', 'partner' => $organization[$type]['id'],
    'partner_label' => ($organization[$type]['number'] ? $organization[$type]['number'] . ' · ' : '') . $organization['displayName'],
    'person' => $contact['id'], 'person_label' => $contact['displayName']]);
if (!$archived && $contact['kind'] === 'individual') {
    $organization = ($customer === null || $roleState($customer) !== 'active') ? $memberPartner('customer') : null;
    if ($organization !== null) {
        if (Session::can('offers.write')) { $quickCreate[] = ['/offers?' . $memberParams($organization, 'customer'), 'file-text', 'Angebot für ' . $organization['displayName'] . ' anlegen']; }
        if (Session::can('orders.write')) { $quickCreate[] = ['/orders?' . $memberParams($organization, 'customer'), 'folder-kanban', 'Regieauftrag für ' . $organization['displayName'] . ' anlegen']; }
    }
    $organization = ($supplier === null || $roleState($supplier) !== 'active') ? $memberPartner('supplier') : null;
    if ($organization !== null && Session::can('purchases.write') && $moduleEnabled('procurement')) {
        $quickCreate[] = ['/purchase-orders?' . $memberParams($organization, 'supplier'), 'shopping-cart', 'Bestellung bei ' . $organization['displayName'] . ' anlegen'];
    }
}
$purchaseStatusLabels = ['draft' => 'Entwurf', 'ordered' => 'Bestellt', 'cancelled' => 'Storniert'];
// RC-022: Die Zahl nennt Beziehungen und Objekte (Rollen selbst sind immer sichtbar); ohne beides keine „(0)“.
$relationCount = count($activeRelations);
$objectCount = count($contact['objects'] ?? []);
$tabTitles = ['relations' => 'Rollen sowie ' . $relationCount . ' aktive ' . ($relationCount === 1 ? 'Beziehung' : 'Beziehungen') . ' und ' . $objectCount . ' ' . ($objectCount === 1 ? 'Objekt' : 'Objekte')];
$tabs = ['overview' => 'Übersicht', 'relations' => 'Rollen & Beziehungen' . ($relationCount + $objectCount > 0 ? ' (' . ($relationCount + $objectCount) . ')' : ''),
    'processes' => 'Vorgänge (' . $processCount . ')', 'documents' => 'Dokumente'];
$canManage = $permissions['roles'] && !$archived;
$relationRow = static function (array $relation, bool $actions) use ($escape, $telHref): string {
    $other = $relation['other'];
    $html = '<div class="contact-relation-row" data-relation="' . $escape($relation['id']) . '">'
        . '<a class="contact-relation-main" href="/contacts/' . $escape(rawurlencode($other['id'])) . '"><strong>' . $escape($other['displayName']) . '</strong>'
        . '<small>' . $escape($relation['function'] !== '' ? $relation['function'] : ($relation['direction'] === 'contact_person' ? 'Ansprechpartner' : 'Ansprechpartner bei')) . '</small></a>'
        . ($relation['primary'] ? '<span class="status-badge status-active">Hauptansprechpartner</span>' : '<span></span>')
        . '<span class="contact-relation-links">'
        . ($other['phone'] !== '' ? '<a href="' . $escape($telHref($other['phone'])) . '" data-icon="phone">' . $escape($other['phone']) . '</a>' : '')
        . ($other['email'] !== '' ? '<a href="mailto:' . $escape($other['email']) . '" data-icon="mail" title="' . $escape($other['email']) . '">' . $escape($other['email']) . '</a>' : '')
        . '</span>';
    if ($actions && $relation['endedAt'] === null) {
        $html .= '<span class="contact-relation-actions"><button class="icon-button" type="button" data-icon="square-pen" data-edit-relation="' . $escape($relation['id']) . '" title="Funktion ändern" aria-label="Funktion ändern"></button>'
            . '<button class="icon-button icon-button-danger" type="button" data-icon="circle-stop" data-end-relation="' . $escape($relation['id']) . '" title="Beziehung beenden" aria-label="Beziehung beenden"></button></span>';
    } elseif ($relation['endedAt'] !== null) {
        $html .= '<span class="muted">beendet ' . $escape((new DateTimeImmutable($relation['endedAt']))->format('d.m.Y')) . '</span>';
    }
    return $html . '</div>';
};
?>
<div id="contact-detail" class="record-detail-page contact-detail" data-contact-id="<?= $escape($contact['id']) ?>" data-version="<?= $escape((string) $contact['version']) ?>"
    data-csrf="<?= $escape($csrfToken) ?>" data-contact="<?= $escape(json_encode($contact, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?>"
    data-books="<?= $escape(json_encode(array_values(array_filter($books, static fn (array $b): bool => $b['canWrite'])), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?>">
    <nav class="breadcrumb" aria-label="Brotkrümelnavigation">
        <ol>
            <li><a href="/contacts">Kontakte</a></li>
            <li aria-current="page"><?= $escape($contact['displayName']) ?></li>
        </ol>
    </nav>
    <div id="contact-message" class="notice" role="status" hidden></div>

    <section class="card order-header-card">
        <div class="page-heading order-detail-heading contact-heading">
            <div class="contact-photo-wrap">
                <?php if ($contact['hasThumbnail']): ?>
                    <img class="contact-photo<?= $isOrg ? ' contact-photo-logo' : '' ?>" src="/api/contacts/<?= $escape(rawurlencode($contact['id'])) ?>/photo?v=<?= $escape((string) $contact['version']) ?>" alt="Foto von <?= $escape($contact['displayName']) ?>" width="72" height="72">
                <?php else: ?>
                    <span class="contact-photo" aria-hidden="true"><?= $escape(\App\Domain\Contact\VCardDocument::initials($contact['displayName'])) ?></span>
                <?php endif; ?>
            </div>
            <div class="order-heading-main">
                <span class="service-number"><?= $isOrg ? 'Organisation' : 'Person' ?><?= $personLine !== '' ? ' · ' . $escape($personLine) : '' ?></span>
                <h1><?= $escape($contact['displayName']) ?></h1>
                <div class="document-status-line">
                    <?= $roleBadge('Kunde', $customer) ?><?= $roleBadge('Lieferant', $supplier) ?>
                    <?php if ($archived): ?><span class="status-badge status-archived">Archiviert</span><?php endif; ?>
                    <?php $remote = $contact['remote'] ?? null; if ($contact['status'] === 'source_missing'): ?><span class="status-badge status-in_progress" title="Auf dem CardDAV-Server gelöscht oder nicht mehr freigegeben; angezeigt wird der letzte bekannte Stand.">Quelle fehlt</span><?php endif; ?>
                    <?php if ($contact['book']['name'] !== ''): ?><span class="status-badge contact-book-badge" data-icon="contact" title="Kontaktbuch"><?= $escape($contact['book']['name']) ?></span><?php endif; ?>
                    <?php if (($remote = $contact['remote'] ?? null) !== null): ?>
                        <?php if ($permissions['write'] || $archived): ?>
                            <span class="status-badge contact-source-badge" data-icon="refresh-cw" title="Externer Kontakt aus „<?= $escape($contact['book']['name']) ?>“ (CardDAV); Änderungen werden direkt auf dem Server gespeichert">CardDAV</span>
                        <?php else: ?>
                            <span class="status-badge contact-source-badge" data-icon="refresh-cw" title="<?= $escape($permissions['readOnlyReason'] ?? 'Kontaktdaten nur lesend') ?>">CardDAV · nur lesend</span>
                        <?php endif; ?>
                        <?php if ($remote['issue'] !== ''): ?><span class="status-badge status-in_progress" title="<?= $escape($remote['issue']) ?>">Prüfhinweis</span><?php endif; ?>
                        <?php if ($remote['bookPaused']): ?><span class="status-badge status-archived">Abgleich pausiert</span><?php endif; ?>
                    <?php endif; ?>
                </div>
                <?php if ($mainPhone !== null || $mainEmail !== null || $mainAddress !== null): ?>
                    <div class="contact-quick-actions" aria-label="Schnellaktionen">
                        <?php if ($mainPhone !== null): ?><a class="button button-light button-small" data-icon="phone" href="<?= $escape($telHref($mainPhone['value'])) ?>" title="<?= $escape($mainPhone['value']) ?>">Anrufen</a><?php endif; ?>
                        <?php if ($mainEmail !== null): ?><a class="button button-light button-small" data-icon="mail" href="mailto:<?= $escape($mainEmail['value']) ?>" title="<?= $escape($mainEmail['value']) ?>">E-Mail</a><?php endif; ?>
                        <?php if ($mainAddress !== null): ?><a class="button button-light button-small" data-icon="map-pin" href="<?= $escape($mapHref($mainAddress)) ?>" target="_blank" rel="noopener noreferrer" title="<?= $escape($addressLine($mainAddress)) ?>">Karte</a><?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
            <div class="order-detail-actions">
                <?php if ($permissions['write'] && !$archived): ?>
                    <a class="button button-light" data-icon="square-pen" href="<?= $escape($contactUrl) ?>/edit">Bearbeiten</a>
                <?php endif; ?>
                <?php if ($permissions['write'] || $permissions['archive'] || ($permissions['copy'] ?? false) || $canManage): ?>
                    <details class="contact-more-actions">
                        <summary class="icon-button" data-icon="ellipsis" title="Weitere Aktionen" aria-label="Weitere Aktionen"></summary>
                        <div class="contact-more-menu">
                            <?php if ($canManage && $roleState($customer) !== 'active'): ?><button type="button" data-role-action="customer:<?= $customer === null ? 'assign' : 'reactivate' ?>" data-icon="user-check"><?= $customer === null ? 'Als Kunde führen' : 'Kundenrolle reaktivieren' ?></button><?php endif; ?>
                            <?php if ($canManage && $roleState($supplier) !== 'active'): ?><button type="button" data-role-action="supplier:<?= $supplier === null ? 'assign' : 'reactivate' ?>" data-icon="truck"><?= $supplier === null ? 'Als Lieferant führen' : 'Lieferantenrolle reaktivieren' ?></button><?php endif; ?>
                            <?php if ($canManage && $roleState($customer) === 'active'): ?><button type="button" class="danger" data-role-action="customer:end" data-icon="circle-stop">Kundenrolle beenden …</button><?php endif; ?>
                            <?php if ($canManage && $roleState($supplier) === 'active'): ?><button type="button" class="danger" data-role-action="supplier:end" data-icon="circle-stop">Lieferantenrolle beenden …</button><?php endif; ?>
                            <?php if ($permissions['move']): ?><button type="button" data-move data-icon="folder-input"><?= $remote !== null ? 'In lokales Kontaktbuch verschieben …' : 'In anderes Kontaktbuch verschieben …' ?></button><?php endif; ?>
                            <?php if ($permissions['copy'] ?? false): ?><button type="button" data-copy data-icon="copy"><?= $remote !== null ? 'Lokale Kopie anlegen …' : 'Kopieren …' ?></button><?php endif; ?>
                            <?php if ($permissions['archive']): ?><button type="button" data-archive="<?= $archived ? '0' : '1' ?>" data-icon="<?= $archived ? 'refresh-cw' : 'archive' ?>"><?= $archived ? 'Kontakt reaktivieren' : 'Kontakt archivieren' ?></button><?php endif; ?>
                            <?php if ($permissions['delete']): ?><button type="button" class="danger" data-delete data-icon="trash"><?= $remote !== null ? 'Kontakt auf dem Server löschen' : 'Kontakt löschen' ?></button><?php endif; ?>
                        </div>
                    </details>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <nav class="tabs order-tabs" aria-label="Kontaktbereiche" role="tablist">
        <?php foreach ($tabs as $key => $label): ?><button class="tab-button<?= $key === 'overview' ? ' active' : '' ?>" type="button" role="tab" aria-selected="<?= $key === 'overview' ? 'true' : 'false' ?>" aria-controls="contact-panel-<?= $escape($key) ?>" data-contact-tab="<?= $escape($key) ?>"<?= isset($tabTitles[$key]) ? ' title="' . $escape($tabTitles[$key]) . '"' : '' ?>><?= $escape($label) ?></button><?php endforeach; ?>
    </nav>

    <div class="tab-panel contact-tab-panel" id="contact-panel-overview" role="tabpanel" data-contact-panel="overview">
        <section class="card">
            <div class="contact-overview-grid">
                <div>
                    <?php if ($communication['phones'] !== []): ?>
                        <h2>Telefon</h2>
                        <dl class="contact-value-list contact-value-compact">
                            <?php foreach ($communication['phones'] as $phone): ?><div data-phone><dt><?= $escape($valueLabel($phone, 'Telefon')) ?></dt><dd><a href="<?= $escape($telHref($phone['value'])) ?>"><?= $escape($phone['value']) ?></a><?php if ($phone['pref'] && count($communication['phones']) > 1): ?><span class="contact-pref" title="Bevorzugt" aria-label="bevorzugt">★</span><?php endif; ?><?= $copyButton($phone['value'], 'Telefonnummer') ?></dd></div><?php endforeach; ?>
                        </dl>
                    <?php endif; ?>
                    <?php if ($communication['emails'] !== []): ?>
                        <h2>E-Mail</h2>
                        <dl class="contact-value-list contact-value-compact">
                            <?php foreach ($communication['emails'] as $email): ?><div data-email><dt><?= $escape($valueLabel($email, 'E-Mail')) ?></dt><dd><a href="mailto:<?= $escape($email['value']) ?>"><?= $escape($email['value']) ?></a><?php if ($email['pref'] && count($communication['emails']) > 1): ?><span class="contact-pref" title="Bevorzugt" aria-label="bevorzugt">★</span><?php endif; ?><?= $copyButton($email['value'], 'E-Mail-Adresse') ?></dd></div><?php endforeach; ?>
                        </dl>
                    <?php endif; ?>
                    <?php if ($card['websites'] !== []): ?>
                        <h2>Website</h2>
                        <dl class="contact-value-list contact-value-plain">
                            <?php foreach ($card['websites'] as $website): $href = $websiteHref($website['value']); ?><div><dd><?php if ($href !== null): ?><a href="<?= $escape($href) ?>" target="_blank" rel="noopener noreferrer"><?= $escape($website['value']) ?></a><?php else: ?><?= $escape($website['value']) ?><?php endif; ?></dd></div><?php endforeach; ?>
                        </dl>
                    <?php endif; ?>
                    <?php if ($communication['phones'] === [] && $communication['emails'] === [] && $card['websites'] === []): ?><h2>Kommunikation</h2><p class="muted">Keine Kommunikationsdaten hinterlegt.</p><?php endif; ?>
                </div>
                <div>
                    <h2>Anschriften</h2>
                    <?php if ($card['addresses'] === []): ?><p class="muted">Keine Anschrift hinterlegt.</p><?php endif; ?>
                    <dl class="contact-value-list">
                        <?php foreach ($card['addresses'] as $address): ?>
                            <div data-address><dt><?= $escape(trim(($purposes[$address['purpose']] ?? 'Adresse') . ($address['label'] !== '' ? ' · ' . $address['label'] : '') . ($address['main'] ? ' · Hauptanschrift' : ''))) ?></dt>
                                <dd><a href="<?= $escape($mapHref($address)) ?>" target="_blank" rel="noopener noreferrer" data-icon="map-pin" title="In Karte öffnen"><?= $escape($addressLine($address) ?: '–') ?></a><?= $copyButton(implode("\n", array_filter([$isOrg ? $contact['displayName'] : trim($contact['displayName'] . ($card['organization'] !== '' ? "\n" . $card['organization'] : '')), $address['extension'] ?? '', trim($address['street'] . ' ' . $address['house_number']), trim($address['postal_code'] . ' ' . $address['city']), $address['country'] !== 'Deutschland' ? $address['country'] : ''])), 'Anschrift') ?></dd></div>
                        <?php endforeach; ?>
                    </dl>
                </div>
            </div>
            <?php if ($card['categories'] !== [] || $card['note'] !== '' || (!$isOrg && ($card['title'] !== '' || $department !== ''))): ?>
                <dl class="object-facts contact-extra-facts">
                    <?php if (!$isOrg && $card['title'] !== ''): ?><div><dt>Funktion / Titel</dt><dd><?= $escape($card['title']) ?></dd></div><?php endif; ?>
                    <?php if (!$isOrg && $department !== ''): ?><div><dt>Abteilung</dt><dd><?= $escape($department) ?></dd></div><?php endif; ?>
                    <?php if ($card['categories'] !== []): ?><div><dt>Kategorien</dt><dd class="contact-badges"><?php foreach ($card['categories'] as $category): ?><span class="status-badge"><?= $escape($category) ?></span><?php endforeach; ?></dd></div><?php endif; ?>
                </dl>
                <?php if ($card['note'] !== ''): ?><p class="order-description contact-note"><strong>Notiz (vCard):</strong> <?= nl2br($escape($card['note'])) ?></p><?php endif; ?>
            <?php endif; ?>
            <?php if ($remote !== null): ?>
                <details class="contact-source-details">
                    <summary>Herkunft und Abgleich</summary>
                    <dl class="object-facts">
                        <div><dt>Quelle</dt><dd>CardDAV<?= $remote['connectionName'] !== '' ? ' · ' . $escape($remote['connectionName']) : '' ?><?= $remote['remoteName'] !== '' ? ' · ' . $escape($remote['remoteName']) : '' ?></dd></div>
                        <div><dt>Kontaktbuch</dt><dd><?= $escape($contact['book']['name']) ?> · <?= $permissions['write'] ? 'Schreiben möglich' : 'nur lesend' ?></dd></div>
                        <div><dt>Letzter Kontaktabgleich</dt><dd><?= $remote['lastSyncSuccessAt'] !== null ? $escape((new DateTimeImmutable((string) $remote['lastSyncSuccessAt']))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('d.m.Y H:i')) : 'noch nicht' ?></dd></div>
                        <?php if ($remote['issue'] !== ''): ?><div><dt>Prüfhinweis</dt><dd><?= $escape($remote['issue']) ?></dd></div><?php endif; ?>
                        <?php if (!$permissions['write'] && ($permissions['readOnlyReason'] ?? null) !== null): ?><div><dt>Schreibschutz</dt><dd><?= $escape($permissions['readOnlyReason']) ?></dd></div><?php endif; ?>
                    </dl>
                    <p class="muted"><?= $permissions['write']
                        ? 'Kontaktdaten werden direkt auf dem CardDAV-Server gespeichert. Geschäftsrollen, Nummern, interne Angaben und Ansprechpartner bleiben nur in Calight.'
                        : 'Kontaktdaten werden vom Server übernommen und können von Ihnen hier nicht geändert werden. Geschäftsrollen und Ansprechpartner bleiben in Calight bearbeitbar.' ?></p>
                    <?php if ($permissions['remoteRefresh']): ?><button class="button button-light button-small" type="button" data-remote-refresh data-icon="refresh-cw">Serverstand laden</button><?php endif; ?>
                </details>
            <?php endif; ?>
        </section>
    </div>

    <div class="tab-panel contact-tab-panel" id="contact-panel-relations" role="tabpanel" data-contact-panel="relations" hidden>
        <?php // Geschäftsrollen (Kunde/Lieferant) und Beziehungen in einem Reiter. ?>
        <div class="contact-role-grid">
            <?php foreach (['customer' => ['Kunde', $customer, 'Kundennummer'], 'supplier' => ['Lieferant', $supplier, 'Lieferantennummer']] as $type => [$label, $role, $numberLabel]): ?>
                <section class="card contact-role-card" data-role-card="<?= $escape($type) ?>">
                    <div class="section-heading">
                        <div><h2><span class="section-icon" data-icon="<?= $type === 'customer' ? 'user-check' : 'truck' ?>" aria-hidden="true"></span><?= $escape($label) ?></h2>
                            <span class="status-badge <?= $roleState($role) === 'active' ? 'status-active' : 'status-archived' ?>"><?= $roleState($role) === 'active' ? 'Aktive Rolle' : ($role === null ? 'Keine Rolle' : 'Rolle beendet') ?></span></div>
                        <?php if ($canManage): ?>
                            <div class="contact-section-actions">
                                <?php if ($role === null): ?>
                                    <button class="button button-light button-small" type="button" data-role-action="<?= $escape($type) ?>:assign" data-icon="plus"><?= $type === 'customer' ? 'Als Kunde führen' : 'Als Lieferant führen' ?></button>
                                <?php elseif ($roleState($role) === 'active'): ?>
                                    <button class="button button-light button-small" type="button" data-role-action="<?= $escape($type) ?>:update" data-icon="square-pen">Bearbeiten</button>
                                <?php else: ?>
                                    <button class="button button-light button-small" type="button" data-role-action="<?= $escape($type) ?>:reactivate" data-icon="refresh-cw">Reaktivieren</button>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    <?php if ($role === null): ?>
                        <p class="muted">Nicht als <?= $escape($label) ?> geführt.</p>
                    <?php else: ?>
                        <dl class="object-facts contact-role-facts">
                            <div><dt><?= $escape($numberLabel) ?></dt><dd><?= $escape((string) ($role['number'] ?: '–')) ?></dd></div>
                            <?php if ($type === 'customer'): ?>
                                <?php if ($role['vatId'] !== ''): ?><div><dt>Umsatzsteuer-ID</dt><dd><?= $escape($role['vatId']) ?></dd></div><?php endif; ?>
                                <?php if (($role['invoiceEmail'] ?? '') !== ''): ?><div><dt>Rechnungs-E-Mail</dt><dd><a href="mailto:<?= $escape($role['invoiceEmail']) ?>"><?= $escape($role['invoiceEmail']) ?></a></dd></div><?php endif; ?>
                                <?php if (($role['ourSupplierNumber'] ?? '') !== ''): ?><div><dt>Unsere Lieferantennr. beim Kunden</dt><dd><?= $escape($role['ourSupplierNumber']) ?></dd></div><?php endif; ?>
                            <?php else: ?>
                                <?php if ($role['customerNumber'] !== ''): ?><div><dt>Unsere Kundennr. beim Lieferanten</dt><dd><?= $escape($role['customerNumber']) ?></dd></div><?php endif; ?>
                                <?php if (($role['orderEmail'] ?? '') !== ''): ?><div><dt>Bestell-E-Mail</dt><dd><a href="mailto:<?= $escape($role['orderEmail']) ?>"><?= $escape($role['orderEmail']) ?></a></dd></div><?php endif; ?>
                                <?php if ($role['orderRecipient'] !== ''): ?><div><dt>Bestell-Empfängerzusatz</dt><dd><?= $escape($role['orderRecipient']) ?></dd></div><?php endif; ?>
                            <?php endif; ?>
                            <?php if ($role['endedAt'] !== null): ?><div><dt>Beendet am</dt><dd><?= $escape((new DateTimeImmutable($role['endedAt']))->format('d.m.Y')) ?></dd></div><?php endif; ?>
                        </dl>
                        <?php if (($role['notes'] ?? '') !== ''): ?><p class="order-description" data-notes><strong>Interne Notiz (nur Calight):</strong> <?= nl2br($escape($role['notes'])) ?></p><?php endif; ?>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>
        </div>

        <div class="contact-role-grid<?= $isOrg ? ' contact-grid-single' : '' ?>">
        <section class="card">
            <div class="section-heading">
                <div><h2><span class="section-icon" data-icon="users" aria-hidden="true"></span>Ansprechpartner</h2></div>
                <?php if ($canManage): ?>
                    <div class="contact-section-actions">
                        <button class="button button-light button-small" type="button" data-link-person data-icon="link">Bestehende Person verknüpfen</button>
                        <a class="button button-light button-small" href="/contacts/new?kind=individual&amp;relate_to=<?= $escape(rawurlencode($contact['id'])) ?>" data-icon="user-plus">Neue Person</a>
                    </div>
                <?php endif; ?>
            </div>
            <?php if ($persons === []): ?><p class="empty-state">Keine Ansprechpartner zugeordnet.</p><?php endif; ?>
            <div class="contact-relation-list"><?php foreach ($persons as $relation) { echo $relationRow($relation, $canManage); } ?></div>
            <?php if ($contact['hiddenRelations'] > 0): ?><p class="muted"><?= $escape((string) $contact['hiddenRelations']) ?> weitere Beziehung(en) ohne Leseberechtigung im Kontaktbuch.</p><?php endif; ?>
        </section>
        <?php if (!$isOrg): ?>
            <section class="card">
                <div class="section-heading">
                    <div><h2><span class="section-icon" data-icon="link" aria-hidden="true"></span>Ansprechpartner bei</h2></div>
                    <?php if ($canManage): ?><button class="button button-light button-small" type="button" data-link-target data-icon="link">Zuordnen</button><?php endif; ?>
                </div>
                <?php if ($memberships === []): ?><p class="empty-state">Diese Person ist keinem anderen Kontakt zugeordnet.</p><?php endif; ?>
                <div class="contact-relation-list"><?php foreach ($memberships as $relation) { echo $relationRow($relation, $canManage); } ?></div>
            </section>
        <?php endif; ?>
        </div>
        <?php if ($contact['objects'] !== null): ?>
            <section class="card" aria-labelledby="contact-objects-title">
                <div class="section-heading"><div><h2 id="contact-objects-title"><span class="section-icon" data-icon="building" aria-hidden="true"></span>Objekte</h2></div></div>
                <?php if ($contact['objects'] === []): ?>
                    <p class="empty-state">Keinem Objekt als Ansprechpartner zugeordnet. Zuordnung erfolgt in der Objektbearbeitung.</p>
                <?php else: ?>
                    <ul class="object-contact-list">
                        <?php foreach ($contact['objects'] as $object): ?>
                            <li class="object-contact-item<?= $object['status'] === 'archived' ? ' archived-row' : '' ?>">
                                <div class="object-contact-main">
                                    <strong><a href="/objects/<?= $escape(rawurlencode($object['id'])) ?>"><?= $escape(trim(($object['number'] ?? '') . ' · ' . $object['name'], ' ·')) ?></a></strong>
                                    <?php if ($object['city'] !== ''): ?><span class="muted">· <?= $escape($object['city']) ?></span><?php endif; ?>
                                    <?php foreach ($object['roles'] as $roleName): ?><span class="status-badge"><?= $escape($roleName) ?></span><?php endforeach; ?>
                                    <?php if ($object['primary']): ?><span class="status-badge status-active">Hauptansprechpartner</span><?php endif; ?>
                                    <?php if ($object['status'] === 'archived'): ?><span class="status-badge status-archived">Objekt archiviert</span><?php endif; ?>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
        <?php endif; ?>
        <?php if ($endedRelations !== []): ?>
            <details class="card contact-ended-relations">
                <summary><strong>Beendete Beziehungen</strong> <span class="muted">(<?= count($endedRelations) ?>)</span></summary>
                <div class="contact-relation-list"><?php foreach ($endedRelations as $relation) { echo $relationRow($relation, false); } ?></div>
            </details>
        <?php endif; ?>
    </div>

    <div class="tab-panel contact-tab-panel" id="contact-panel-processes" role="tabpanel" data-contact-panel="processes" hidden>
        <?php if ($quickCreate !== []): ?>
            <div class="contact-section-actions contact-quick-create">
                <?php foreach ($quickCreate as [$href, $icon, $label]): ?><a class="button button-light button-small" href="<?= $escape($href) ?>" data-icon="<?= $escape($icon) ?>"><?= $escape($label) ?></a><?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if ($customer === null && $supplier === null && $personProcessCount === 0): ?>
            <section class="card"><p class="empty-state contact-empty">Vorgänge entstehen über die Geschäftsrollen Kunde bzw. Lieferant<?= $isOrg ? '' : ' oder als Ansprechpartner' ?>.</p></section>
        <?php endif; ?>
        <?php if ($customer !== null && $canReadOffers): ?>
            <section class="card">
                <div class="section-heading"><div><h2><span class="section-icon" data-icon="file-text" aria-hidden="true"></span>Angebote (<?= count($offers) ?>)</h2></div></div>
                <?php if ($offers === []): ?><p class="empty-state contact-empty">Noch keine Angebote für diesen Kunden.</p><?php else: ?>
                    <div class="offer-detail-list">
                        <?php foreach ($offers as $item):
                            $handover = $item['status'] === 'draft' ? null : ($item['handedOverOn'] ?? null); // tatsächliches Abgabedatum (Migration 0004)
                            $displayDate = $handover ?? $item['updatedAt'];
                            $object = trim(($item['objectNumber'] ?? '') . ' · ' . ($item['objectName'] ?? ''), ' ·'); ?>
                            <div class="offer-detail-row">
                                <a class="offer-detail-main" href="/offers/<?= $escape(rawurlencode($item['id'])) ?>"><strong><?= $escape($item['title']) ?></strong><small><?= $escape($item['offerNumber'] ?: 'Entwurf ohne Nummer') ?><?= ($item['revision'] ?? 0) > 0 ? ' · Revision ' . $escape((string) $item['revision']) : '' ?><?= $object !== '' ? ' · Objekt ' . $escape($object) : '' ?></small></a>
                                <span class="status-badge status-<?= $escape($item['status']) ?>"><?= $escape($offerStatusLabels[$item['status']] ?? $item['status']) ?></span>
                                <span><?= ($item['documentType'] ?? 'offer') === 'change_order' ? 'Nachtrag' : 'Angebot' ?></span>
                                <time datetime="<?= $escape($displayDate) ?>"><?= $escape((new DateTimeImmutable($displayDate))->format($handover !== null ? 'd.m.Y' : 'd.m.Y H:i')) ?></time>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>
        <?php if ($customer !== null && $canReadOrders): ?>
            <section class="card">
                <div class="section-heading"><div><h2><span class="section-icon" data-icon="clipboard-list" aria-hidden="true"></span>Aufträge (<?= count($orders) ?>)</h2></div></div>
                <?php if ($orders === []): ?><p class="empty-state contact-empty">Noch keine Aufträge für diesen Kunden.</p><?php else: ?>
                    <div class="offer-detail-list">
                        <?php foreach ($orders as $item): $object = trim(($item['objectNumber'] ?? '') . ' · ' . ($item['objectName'] ?? ''), ' ·'); ?>
                            <div class="offer-detail-row">
                                <a class="offer-detail-main" href="/orders/<?= $escape(rawurlencode($item['id'])) ?>"><strong><?= $escape($item['title']) ?></strong><small><?= $escape($item['orderNumber']) ?><?= $object !== '' ? ' · Objekt ' . $escape($object) : '' ?></small></a>
                                <span class="status-badge status-<?= $escape($item['status']) ?>"><?= $escape($orderStatusLabels[$item['status']] ?? $item['status']) ?></span>
                                <span><?= $item['orderType'] === 'regie' ? 'Regie' : 'Angebot' ?></span>
                                <time datetime="<?= $escape($item['orderDate']) ?>"><?= $escape((new DateTimeImmutable($item['orderDate']))->format('d.m.Y')) ?></time>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>
        <?php if ($supplier !== null && $canReadPurchases): ?>
            <section class="card">
                <div class="section-heading"><div><h2><span class="section-icon" data-icon="shopping-cart" aria-hidden="true"></span>Bestellungen (<?= $escape((string) $purchaseOrderTotal) ?>)</h2></div>
                    <?php if ($purchaseOrderTotal > count($purchaseOrders)): ?><a class="button button-light" data-icon="shopping-cart" href="/purchase-orders?supplier=<?= $escape(rawurlencode($supplier['id'])) ?>">Alle anzeigen</a><?php endif; ?></div>
                <?php if ($purchaseOrders === []): ?><p class="empty-state contact-empty">Noch keine Bestellungen bei diesem Lieferanten.</p><?php else: ?>
                    <div class="offer-detail-list">
                        <?php foreach ($purchaseOrders as $item): ?>
                            <div class="offer-detail-row">
                                <a class="offer-detail-main" href="/purchase-orders/<?= $escape(rawurlencode($item['id'])) ?>"><strong><?= $escape($item['title'] ?: 'Bestellung') ?></strong><small><?= $escape($item['orderNumber'] ?: 'Entwurf ohne Nummer') ?><?= $item['jobNumber'] ? ' · Auftrag ' . $escape($item['jobNumber']) : '' ?></small></a>
                                <span class="status-badge status-<?= $escape($item['status']) ?>"><?= $escape($item['statusLabel']) ?></span>
                                <span><?= $escape($item['deliveryLabel']) ?></span>
                                <time datetime="<?= $escape((string) $item['orderDate']) ?>"><?= $item['orderDate'] ? $escape((new DateTimeImmutable($item['orderDate']))->format('d.m.Y')) : '–' ?></time>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>
        <?php if ($personProcessCount > 0): ?>
            <section class="card">
                <div class="section-heading"><div><h2><span class="section-icon" data-icon="user" aria-hidden="true"></span>Als Ansprechpartner (<?= $personProcessCount ?>)</h2></div></div>
                <div class="offer-detail-list">
                    <?php foreach ($asContactPerson['offers'] as $item): ?>
                        <div class="offer-detail-row">
                            <a class="offer-detail-main" href="/offers/<?= $escape(rawurlencode($item['id'])) ?>"><strong><?= $escape($item['title'] ?: 'Angebot') ?></strong><small><?= $escape($item['offer_number'] ?: 'Entwurf ohne Nummer') ?><?= ($item['partner_name'] ?? '') !== '' ? ' · ' . $escape($item['partner_name']) : '' ?></small></a>
                            <span class="status-badge status-<?= $escape($item['status']) ?>"><?= $escape($offerStatusLabels[$item['status']] ?? $item['status']) ?></span>
                            <span>Angebot</span>
                            <time datetime="<?= $escape($item['updated_at']) ?>"><?= $escape((new DateTimeImmutable($item['updated_at']))->format('d.m.Y')) ?></time>
                        </div>
                    <?php endforeach; ?>
                    <?php foreach ($asContactPerson['orders'] as $item): ?>
                        <div class="offer-detail-row">
                            <a class="offer-detail-main" href="/orders/<?= $escape(rawurlencode($item['id'])) ?>"><strong><?= $escape($item['title']) ?></strong><small><?= $escape($item['order_number']) ?><?= ($item['partner_name'] ?? '') !== '' ? ' · ' . $escape($item['partner_name']) : '' ?></small></a>
                            <span class="status-badge status-<?= $escape($item['status']) ?>"><?= $escape($orderStatusLabels[$item['status']] ?? $item['status']) ?></span>
                            <span>Auftrag</span>
                            <time datetime="<?= $escape($item['order_date']) ?>"><?= $escape((new DateTimeImmutable($item['order_date']))->format('d.m.Y')) ?></time>
                        </div>
                    <?php endforeach; ?>
                    <?php foreach ($asContactPerson['purchaseOrders'] as $item): ?>
                        <div class="offer-detail-row">
                            <a class="offer-detail-main" href="/purchase-orders/<?= $escape(rawurlencode($item['id'])) ?>"><strong><?= $escape($item['title'] ?: 'Bestellung') ?></strong><small><?= $escape($item['order_number']) ?><?= ($item['partner_name'] ?? '') !== '' ? ' · ' . $escape($item['partner_name']) : '' ?></small></a>
                            <span class="status-badge status-<?= $escape($item['status']) ?>"><?= $escape($purchaseStatusLabels[$item['status']] ?? $item['status']) ?></span>
                            <span>Bestellung</span>
                            <time datetime="<?= $escape((string) $item['order_date']) ?>"><?= $item['order_date'] ? $escape((new DateTimeImmutable($item['order_date']))->format('d.m.Y')) : '–' ?></time>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>
    </div>

    <div class="tab-panel contact-tab-panel" id="contact-panel-documents" role="tabpanel" data-contact-panel="documents" hidden>
        <?php
        // Dokumente bleiben an ihren bisherigen Zielen: Kunden über die Kundenrolle, sonst am Kontakt.
        $documentTarget = $customer !== null ? ['customer', (string) $customer['id']] : ['contact', (string) $contact['id']];
        $documentWritePermission = 'contacts.write';
        $documentContacts = $customer !== null ? array_map(static fn (array $r): array => ['id' => $r['other']['id'], 'name' => $r['other']['displayName']], $persons) : [];
        if (Session::can('documents.read')) {
            require dirname(__DIR__) . '/partials/document-section.php';
        } else { ?>
            <section class="card"><p class="empty-state">Keine Berechtigung für Dokumente.</p></section>
        <?php } ?>
    </div>
</div>
<script src="/assets/contacts.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/contacts.js')) ?>" defer></script>
<script src="/assets/contact-detail.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/contact-detail.js')) ?>" defer></script>
