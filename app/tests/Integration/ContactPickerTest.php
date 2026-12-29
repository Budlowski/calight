<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Application;
use App\Application\Bootstrap;
use App\Application\BusinessPartnerInfo;
use App\Application\Config;
use App\Application\OfferPdfService;
use App\Application\OfferService;
use App\Application\OrderService;
use App\Domain\Calculation\PriceCalculator;
use App\Domain\Offer\OfferCalculator;
use App\Domain\Offer\OfferValidator;
use App\Http\Request;
use App\Http\Response;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Infrastructure\Persistence\OfferJsonStore;
use App\Infrastructure\Persistence\OfferRepository;
use App\Infrastructure\Persistence\OrderRepository;
use App\Infrastructure\Persistence\ObjectLookupRepository;
use App\Security\AuthorizationPolicy;
use App\Support\Uuid;
use App\Tests\TestCase;
use PDO;

/**
 * Phase 4.3: einheitliche Geschäftspartnerauswahl in Vorgängen – Suche und Rechte,
 * Ansprechpartner und Anschriften in Angeboten, Aufträgen, Rapporten und Bestellungen,
 * historische Datenstände sowie Regressionen aus 4fdeacc (Adresszusatz, Organisation in der
 * Übersicht, Rollenvergabe bei der Anlage, Erhalt von vCard-Eigenschaften).
 * Ausschließlich temporäre SQLite-Datenbanken.
 */
final class ContactPickerTest extends TestCase
{
    public function testPickerSearchesOnlyActiveRolesAndRespectsProcessPermissions(): void
    {
        $this->withApplication(function (Application $app, PDO $pdo): void {
            $this->login('office');
            $setup = $this->setupPartners($app);
            $found = $this->data($app->handle($this->get('/api/contact-picker', ['purpose' => 'offers', 'q' => 'muster'])));
            $this->assertSame([$setup['customer']], array_column($found['items'], 'id'), 'Nur der aktive Kunde, keine beendete Rolle, kein Kontakt ohne Rolle.');
            $item = $found['items'][0];
            $this->assertSame(['id', 'number', 'name', 'kind', 'place'], array_keys($item), 'Kompakte Treffer ohne Kommunikationsdaten.');
            $this->assertSame('71139 Ehningen', $item['place']);
            $this->assertTrue($found['capabilities']['create'] && $found['capabilities']['assign'], 'Büro darf anlegen und zuweisen.');
            foreach (['ehningen', 'info@muster.test', '0711 4711', $item['number']] as $term) {
                $this->assertSame([$setup['customer']], array_column($this->data($app->handle($this->get('/api/contact-picker', ['purpose' => 'orders', 'q' => $term])))['items'], 'id'), "Suche nach {$term}");
            }
            $this->assertSame([], $this->data($app->handle($this->get('/api/contact-picker', ['purpose' => 'offers', 'q' => 'Ohne Rolle'])))['items'], 'Kontakte ohne Rolle erscheinen nie.');
            $this->assertSame([], $this->data($app->handle($this->get('/api/contact-picker', ['purpose' => 'offers', 'q' => 'Beendet'])))['items'], 'Beendete Rollen erscheinen nicht.');
            $suppliers = $this->data($app->handle($this->get('/api/contact-picker', ['purpose' => 'purchases', 'q' => 'Lieferwerk'])));
            $this->assertSame([$setup['supplier']], array_column($suppliers['items'], 'id'), 'Lieferantenauswahl über dieselbe Komponente.');

            $partner = $this->data($app->handle($this->get('/api/contact-picker/' . $setup['customer'], ['purpose' => 'offers'])));
            $this->assertSame([[$setup['person'], 'Bauleitung', true]], array_map(static fn (array $p): array => [$p['id'], $p['function'], $p['primary']], $partner['persons']), 'Ansprechpartner aus den Beziehungen, Hauptansprechpartner markiert.');
            $this->assertSame(['id', 'name', 'function', 'primary'], array_keys($partner['persons'][0]), 'Ansprechpartner ohne Kommunikationsdaten in der Auswahl.');
            $invoice = array_values(array_filter($partner['addresses'], static fn (array $a): bool => $a['purpose'] === 'billing'))[0];
            $site = array_values(array_filter($partner['addresses'], static fn (array $a): bool => $a['purpose'] === 'site'))[0];
            $this->assertSame($invoice['key'], $partner['suggestedAddress'], 'Rechnungsanschrift wird vorgeschlagen.');
            $this->assertSame(['c/o Bauamt', 'Bauweg 3', '70000 Stuttgart'], $site['lines'], 'Adresszusatz wird übernommen.');

            // Monteure: Auswahl nur für ihre Vorgänge (Rapporte, Berichte), keine Neuanlage, keine Angebote.
            $this->login('technician');
            $this->assertSame(403, $app->handle($this->get('/api/contact-picker', ['purpose' => 'offers', 'q' => 'muster']))->status);
            $this->assertSame(403, $app->handle($this->get('/api/contact-picker', ['purpose' => 'purchases', 'q' => 'lieferwerk']))->status);
            $technician = $this->data($app->handle($this->get('/api/contact-picker', ['purpose' => 'workreports', 'q' => 'muster'])));
            $this->assertSame([$setup['customer']], array_column($technician['items'], 'id'), 'Bisherige Kundenauswahl der Monteure bleibt.');
            $this->assertTrue(!$technician['capabilities']['create'] && !$technician['capabilities']['assign'], 'Monteure legen keine Kontakte an.');
            $this->assertSame(200, $app->handle($this->get('/api/contact-picker', ['purpose' => 'daily', 'q' => 'muster']))->status);
            $this->assertSame(403, $app->handle($this->get('/api/contacts/search', ['q' => 'muster']))->status, 'Kein allgemeiner Kontaktzugriff.');
            $this->assertSame(422, $app->handle($this->get('/api/contact-picker', ['purpose' => 'unbekannt']))->status, 'Unbekannter Zweck.');
            $this->assertSame(['dashboard.read'], AuthorizationPolicy::required(new Request('GET', '/api/contact-picker/x', [], [], [], '')));
        });
    }

    public function testOffersOrdersAndReportsValidateAndKeepContactPersons(): void
    {
        $this->withApplication(function (Application $app, PDO $pdo, string $tmp): void {
            $this->login('office');
            $setup = $this->setupPartners($app);
            $site = $this->addressKey($pdo, $setup['customerContact'], 'site');

            // Angebot mit Ansprechpartner und Baustellenanschrift; fremde Personen und beendete Kunden werden abgelehnt.
            $offer = $this->post($app, '/api/offers', ['customerId' => $setup['customer'], 'title' => 'Dach', 'contactPersonId' => $setup['person'], 'addressKey' => $site]);
            $this->assertSame(201, $offer->status, $offer->body);
            $offerId = (string) json_decode($offer->body, true)['id'];
            $row = $pdo->query('SELECT contact_person_id, customer_address_key FROM offers WHERE id = ' . $pdo->quote($offerId))->fetch(PDO::FETCH_ASSOC);
            $this->assertSame([$setup['person'], $site], [$row['contact_person_id'], $row['customer_address_key']]);
            $this->assertSame(422, $this->post($app, '/api/offers', ['customerId' => $setup['customer'], 'title' => 'X', 'contactPersonId' => $setup['supplierPerson']])->status, 'Person eines anderen Partners.');
            $this->assertSame(422, $this->post($app, '/api/offers', ['customerId' => $setup['ended'], 'title' => 'X'])->status, 'Beendete Kundenrolle.');
            $this->assertSame(422, $this->send($app, 'PUT', "/api/offers/{$offerId}/partner", ['contactPersonId' => '', 'addressKey' => 'gibt-es-nicht'])->status, 'Unbekannte Anschrift.');
            $selection = $this->offerService($pdo, $tmp)->partnerSelection($offerId);
            $this->assertSame(['Erika Muster', ['c/o Bauamt', 'Bauweg 3', '70000 Stuttgart']], [$selection['personName'], $selection['addressLines']]);

            // Auftrag aus dem angenommenen Angebot übernimmt den Ansprechpartner; danach unabhängig.
            $offerService = $this->offerService($pdo, $tmp);
            $loaded = $offerService->loadDraft($offerId);
            $document = $loaded['offer'];
            $document['nodes'] = [['id' => Uuid::v4(), 'type' => 'position', 'positionType' => 'normal', 'workStatus' => 'done', 'shortText' => 'Leistung', 'longText' => '', 'quantity' => '1.000', 'unit' => 'Stk.', 'manualUnitPrice' => '100.00', 'components' => []]];
            $etag = $offerService->saveDraft($offerId, $document, $loaded['etag']);
            $offerService->submitOffer($offerId, $etag, null, '2026-12-17', true);
            $offerService->changeStatus($offerId, 'submitted', 'commissioned');
            $orders = new OrderService($pdo, new OrderRepository($pdo), new OfferRepository($pdo), $offerService, new NumberRangeRepository($pdo));
            $order = $orders->createFromOffer($offerId);
            $this->assertSame([[$setup['person'], true, 'Bauleitung']], array_map(static fn (array $c): array => [$c['id'], $c['primary'], $c['function']], $order['contacts']), 'Ansprechpartner aus dem Angebot übernommen.');
            $this->assertSame('0170 555', $order['contacts'][0]['mobile'], 'Kommunikationsdaten für die Auftragsansicht.');

            // Mehrere Ansprechpartner, höchstens einer als Hauptansprechpartner.
            $second = $this->createPerson($app, $setup['customerContact'], 'Max', 'Planer', 'Planung');
            $updated = $this->send($app, 'PUT', "/api/orders/{$order['id']}/contacts", ['contacts' => [['id' => $setup['person'], 'primary' => false], ['id' => $second, 'primary' => true]]]);
            $this->assertSame(200, $updated->status, $updated->body);
            $this->assertSame([$second, $setup['person']], array_column($this->data($updated)['contacts'], 'id'), 'Hauptansprechpartner zuerst.');
            $this->assertSame(422, $this->send($app, 'PUT', "/api/orders/{$order['id']}/contacts", ['contacts' => [['id' => $setup['person'], 'primary' => true], ['id' => $second, 'primary' => true]]])->status);
            $this->assertSame(422, $this->send($app, 'PUT', "/api/orders/{$order['id']}/contacts", ['contacts' => [['id' => $setup['supplierPerson']]]])->status, 'Nur Personen des Auftragskunden.');
            $this->assertSame($setup['person'], $pdo->query('SELECT contact_person_id FROM offers WHERE id = ' . $pdo->quote($offerId))->fetchColumn(), 'Angebot bleibt unverändert.');
            $mobile = (new OrderRepository($pdo))->executionContext($order['id']);
            $this->assertSame(['Max Planer', 'Erika Muster'], array_column($mobile['contacts'], 'first_name'), 'Mobile Auftragsansicht zeigt die zugeordneten Ansprechpartner.');

            // Beendete Beziehung: bestehende Zuordnung bleibt nachvollziehbar, neue Zuordnung nicht mehr möglich.
            $relation = (string) $pdo->query('SELECT id FROM contact_relations WHERE person_contact_id = ' . $pdo->quote($second))->fetchColumn();
            $this->assertSame(200, $this->post($app, "/api/contacts/{$setup['customerContact']}/relations/{$relation}/end", [])->status);
            $kept = $orders->detail($order['id'])['contacts'];
            $this->assertSame([true, false], array_column($kept, 'inactive'), 'Beendete Beziehung bleibt sichtbar und gekennzeichnet.');
            $this->assertSame(200, $this->send($app, 'PUT', "/api/orders/{$order['id']}/contacts", ['contacts' => array_map(static fn (array $c): array => ['id' => $c['id'], 'primary' => $c['primary']], $kept)])->status, 'Bestehende Zuordnung bleibt speicherbar.');
            $regie = $this->post($app, '/api/orders', ['customerId' => $setup['customer'], 'title' => 'Regie', 'contacts' => [['id' => $second, 'primary' => true]]]);
            $this->assertSame(422, $regie->status, 'Neue Zuordnung einer beendeten Beziehung.');
            $this->assertSame(422, $this->post($app, '/api/orders', ['customerId' => $setup['ended'], 'title' => 'Regie'])->status, 'Regieauftrag nur für aktive Kunden.');

            // Rapport: Ansprechpartner wird als Text übernommen und bleibt verknüpft.
            $report = $this->post($app, '/api/work-reports', ['customerId' => $setup['customer'], 'contactPersonId' => $setup['person']]);
            $this->assertSame(201, $report->status, $report->body);
            $reportRow = $pdo->query('SELECT contact_person, contact_person_id FROM work_reports WHERE id = ' . $pdo->quote((string) $this->data($report)['id']))->fetch(PDO::FETCH_ASSOC);
            $this->assertSame(['Erika Muster', $setup['person']], [$reportRow['contact_person'], $reportRow['contact_person_id']]);
            $this->assertSame(422, $this->post($app, '/api/work-reports', ['customerId' => $setup['customer'], 'contactPersonId' => $setup['supplierPerson']])->status);

            // Personen mit Vorgängen lassen sich nicht löschen.
            $references = (new \App\Infrastructure\Persistence\ContactRepository($pdo))->references($setup['person']);
            $this->assertTrue($references['processes'] >= 3, 'Vorgänge zählen als Verweis.');
        });
    }

    /**
     * UI/UX-Überarbeitung: Empfänger regulärer Angebotsentwürfe ist über die zentrale Auswahl
     * änderbar. Ansprechpartner und Anschrift werden gegen den neuen Kunden geprüft; Positionen
     * bleiben; ausgegebene Stände, Revisionen und Nachträge bleiben gebunden.
     */
    public function testDraftRecipientCanChangeWithRevalidatedPartnerDetails(): void
    {
        $this->withApplication(function (Application $app, PDO $pdo, string $tmp): void {
            $this->login('office');
            $setup = $this->setupPartners($app);
            $other = $this->data($this->post($app, '/api/contacts', ['card' => ['kind' => 'org', 'organization' => 'Neukunde GmbH',
                'addresses' => [['purpose' => 'invoice', 'street' => 'Neuweg', 'house_number' => '1', 'postal_code' => '72070', 'city' => 'Tübingen', 'main' => true]]], 'customer_role' => true]))['id'];
            $otherPerson = $this->createPerson($app, $other, 'Nina', 'Neu', 'Einkauf', true);
            $otherCustomer = (string) $this->data($app->handle($this->get('/api/contacts/' . $other)))['customer']['id'];
            $offerId = (string) json_decode($this->post($app, '/api/offers', ['customerId' => $setup['customer'], 'title' => 'Dach', 'contactPersonId' => $setup['person']])->body, true)['id'];
            $service = $this->offerService($pdo, $tmp);
            $loaded = $service->loadDraft($offerId);
            $document = $loaded['offer'];
            $document['nodes'] = [['id' => Uuid::v4(), 'type' => 'position', 'positionType' => 'normal', 'workStatus' => 'done', 'shortText' => 'Leistung', 'longText' => '', 'quantity' => '1.000', 'unit' => 'Stk.', 'manualUnitPrice' => '100.00', 'components' => []]];
            $service->saveDraft($offerId, $document, $loaded['etag']);

            $put = fn (array $body): Response => $this->send($app, 'PUT', "/api/offers/{$offerId}/partner", $body);
            $this->assertSame(422, $put(['customerId' => $otherCustomer, 'contactPersonId' => $setup['person'], 'addressKey' => ''])->status, 'Ansprechpartner des bisherigen Kunden wird nicht übernommen.');
            $this->assertSame(422, $put(['customerId' => $setup['ended'], 'contactPersonId' => '', 'addressKey' => ''])->status, 'Beendete Kundenrolle.');
            $this->assertSame($setup['customer'], (string) $pdo->query('SELECT customer_id FROM offers WHERE id = ' . $pdo->quote($offerId))->fetchColumn(), 'Abgelehnte Wechsel ändern nichts.');

            $changed = $put(['customerId' => $otherCustomer, 'contactPersonId' => $otherPerson, 'addressKey' => '']);
            $this->assertSame(200, $changed->status, $changed->body);
            $this->assertTrue($this->data($changed)['reload']);
            $row = $pdo->query('SELECT customer_id, contact_person_id FROM offers WHERE id = ' . $pdo->quote($offerId))->fetch(PDO::FETCH_ASSOC);
            $this->assertSame([$otherCustomer, $otherPerson], [$row['customer_id'], $row['contact_person_id']]);
            $reloaded = $service->loadDraft($offerId);
            $this->assertSame($otherCustomer, $reloaded['offer']['customerId'], 'Dokument und Metadaten stimmen überein.');
            $this->assertSame('Leistung', $reloaded['offer']['nodes'][0]['shortText'], 'Positionen bleiben erhalten.');
            $service->saveDraft($offerId, $reloaded['offer'], $reloaded['etag']);
            $this->assertTrue($service->partnerSelection($offerId)['customerChangeable']);

            // Sperre eines anderen Benutzers verhindert den Wechsel.
            $pdo->exec("INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES('u-admin','admin-test','hash','Admin','admin',1,'2026-11-01T00:00:00Z','2026-11-01T00:00:00Z')");
            (new \App\Application\DocumentLockService($pdo, new \App\Infrastructure\Persistence\DocumentLockRepository($pdo)))->acquire('offer', $offerId, ['id' => 'u-admin', 'role' => 'admin', 'displayName' => 'Admin']);
            $this->assertSame(409, $put(['customerId' => $setup['customer'], 'contactPersonId' => '', 'addressKey' => ''])->status);
            $pdo->exec('DELETE FROM document_locks');

            // Ausgegebene Stände sind gebunden; die Revision behält den Empfänger.
            $current = $service->loadDraft($offerId);
            $service->submitOffer($offerId, $current['etag'], null, '2026-12-17', true);
            $this->assertSame(409, $put(['customerId' => $setup['customer'], 'contactPersonId' => '', 'addressKey' => ''])->status, 'Abgegebenes Angebot.');
            $revision = $service->createRevision($offerId);
            $revisionId = (string) ($revision['id'] ?? $revision['offerId'] ?? '');
            $this->assertTrue(!$service->partnerSelection($revisionId)['customerChangeable']);
            $this->assertSame(409, $this->send($app, 'PUT', "/api/offers/{$revisionId}/partner", ['customerId' => $setup['customer'], 'contactPersonId' => '', 'addressKey' => ''])->status, 'Revision.');
        });
    }

    public function testPurchaseOrderSnapshotKeepsContactPersonAndAddressAfterContactChanges(): void
    {
        $this->withApplication(function (Application $app, PDO $pdo): void {
            $this->login('office');
            $setup = $this->setupPartners($app);
            $order = $this->post($app, '/api/purchase-orders', ['supplierId' => $setup['supplier'], 'contactPersonId' => $setup['supplierPerson'], 'origin' => 'external', 'orderDate' => '2026-12-17']);
            $this->assertSame(201, $order->status, $order->body);
            $id = (string) $this->data($order)['id'];
            $snapshot = json_decode((string) $pdo->query('SELECT supplier_snapshot FROM purchase_orders WHERE id = ' . $pdo->quote($id))->fetchColumn(), true);
            $this->assertSame(['Paul Lager', 'Innendienst', 'Halle B', 'Industriestraße 5'], [$snapshot['contactPerson']['name'], $snapshot['contactPerson']['function'], $snapshot['extension'], trim($snapshot['street'] . ' ' . $snapshot['houseNumber'])]);

            // Spätere Kontaktänderungen verändern den festgehaltenen Datenstand nicht.
            $contact = $this->data($app->handle($this->get('/api/contacts/' . $setup['supplierContact'])));
            $card = $contact['card'];
            $card['addresses'][0]['street'] = 'Neue Straße';
            $card['addresses'][0]['extension'] = '';
            $this->assertSame(200, $this->send($app, 'PUT', '/api/contacts/' . $setup['supplierContact'], ['card' => $card, 'version' => $contact['version']])->status);
            $after = json_decode((string) $pdo->query('SELECT supplier_snapshot FROM purchase_orders WHERE id = ' . $pdo->quote($id))->fetchColumn(), true);
            $this->assertSame($snapshot, $after, 'Bestellung mit festgehaltenem Datenstand bleibt unverändert.');
            $this->assertSame(422, $this->post($app, '/api/purchase-orders', ['supplierId' => $setup['supplier'], 'contactPersonId' => $setup['person']])->status, 'Person eines anderen Partners.');
            $draft = $this->post($app, '/api/purchase-orders', ['supplierId' => $setup['supplier']]);
            $this->assertSame(201, $draft->status, $draft->body);
            $this->assertSame(null, $pdo->query('SELECT contact_person_id FROM purchase_orders WHERE id = ' . $pdo->quote((string) $this->data($draft)['id']))->fetchColumn() ?: null, 'Ansprechpartner bleibt optional.');
        });
    }

    public function testContactRegressionsFromUiRefinement(): void
    {
        $this->withApplication(function (Application $app, PDO $pdo): void {
            $this->login('office');
            $setup = $this->setupPartners($app);
            // Direkte Rollenvergabe bei der Anlage (Anlegen-Button je Reiter).
            $created = $this->data($this->post($app, '/api/contacts', ['card' => ['kind' => 'org', 'organization' => 'Direkt AG'], 'supplier_role' => true]));
            $detail = $this->data($app->handle($this->get('/api/contacts/' . $created['id'])));
            $this->assertSame(['active', null], [$detail['supplier']['state'], $detail['customer']]);

            // Verknüpfte Organisation in der Übersicht bei Personen.
            $page = $this->data($app->handle($this->get('/api/contacts', ['q' => 'Erika'])));
            $this->assertSame('Muster Bau GmbH', $page['items'][0]['linkedOrganization'] ?? null);

            // Adresszusatz bleibt beim Bearbeiten erhalten, auch wenn ein Aufrufer ihn nicht kennt;
            // unbekannte vCard-Eigenschaften bleiben unverändert.
            $vcard = (string) $pdo->query('SELECT vcard FROM contacts WHERE id = ' . $pdo->quote($setup['customerContact']))->fetchColumn();
            $pdo->prepare('UPDATE contacts SET vcard = :vcard WHERE id = :id')->execute(['vcard' => str_replace("END:VCARD", "X-FREMD:bleibt\r\nEND:VCARD", $vcard), 'id' => $setup['customerContact']]);
            $contact = $this->data($app->handle($this->get('/api/contacts/' . $setup['customerContact'])));
            $card = $contact['card'];
            $siteIndex = array_search('site', array_column($card['addresses'], 'purpose'), true);
            $this->assertSame('c/o Bauamt', $card['addresses'][$siteIndex]['extension']);
            unset($card['addresses'][$siteIndex]['extension']);
            $card['note'] = 'geändert';
            $this->assertSame(200, $this->send($app, 'PUT', '/api/contacts/' . $setup['customerContact'], ['card' => $card, 'version' => $contact['version']])->status);
            $saved = (string) $pdo->query('SELECT vcard FROM contacts WHERE id = ' . $pdo->quote($setup['customerContact']))->fetchColumn();
            $this->assertTrue(str_contains($saved, 'c/o Bauamt'), 'Adresszusatz ohne Feld im Aufruf bleibt.');
            $this->assertTrue(str_contains($saved, 'X-FREMD:bleibt'), 'Unbekannte Eigenschaft bleibt.');
            $addresses = (new BusinessPartnerInfo($pdo))->addresses($setup['customerContact']);
            $this->assertSame(count($addresses), count(array_unique(array_column($addresses, 'key'))), 'Eindeutige Anschriftenschlüssel.');
        });
    }

    public function testLegacyPartnerRoutesRedirectRespectBooksAndNeverWrite(): void
    {
        $this->withApplication(function (Application $app, PDO $pdo): void {
            $this->login('office');
            $setup = $this->setupPartners($app);
            // Lesbarer Kunde: alte Bearbeitungsseite leitet in den Kontakteditor (verlustfrei, Versionsprüfung).
            $edit = $app->handle($this->get('/customers/' . $setup['customer'] . '/edit'));
            $this->assertSame('/contacts/' . $setup['customerContact'] . '/edit', $edit->headers['Location'] ?? null);

            // Kunde und Lieferant in einem Buch ohne Rechte für Büro: keine Weiterleitung, keine Daten.
            $pdo->exec("INSERT INTO contact_books(id, kind, name, created_at, updated_at) VALUES('book-private', 'local', 'Privat', '2026-12-01T00:00:00Z', '2026-12-01T00:00:00Z')");
            $move = $pdo->prepare("UPDATE contacts SET book_id = 'book-private' WHERE id = :id");
            $move->execute(['id' => $setup['customerContact']]);
            $move->execute(['id' => $setup['supplierContact']]);
            $this->assertSame(404, $app->handle($this->get('/customers/' . $setup['customer']))->status, 'Keine Kundenansicht ohne Buchrecht.');
            $this->assertSame(404, $app->handle($this->get('/customers/' . $setup['customer'] . '/edit'))->status);
            // Geschäftspartnerinformation in Vorgängen bleibt unabhängig vom Buch (Konzept 7.3/7.4).
            $found = $this->data($app->handle($this->get('/api/contact-picker', ['purpose' => 'offers', 'q' => 'muster'])));
            $this->assertSame([$setup['customer']], array_column($found['items'], 'id'));

            // Entfernte Schreibwege (Phase 4.5, Routen vor 1.0.0 entfernt): abgelehnt, keine Änderung – auch mit Buchrecht.
            $move->execute(['id' => $setup['customerContact']]);
            $pdo->exec("UPDATE contacts SET book_id = (SELECT id FROM contact_books WHERE is_default = 1) WHERE book_id = 'book-private'");
            $before = (string) $pdo->query("SELECT group_concat(id || version, ',') FROM contacts")->fetchColumn();
            $roles = (string) $pdo->query("SELECT (SELECT group_concat(id || active, ',') FROM customers) || '/' || (SELECT group_concat(id || active, ',') FROM suppliers)")->fetchColumn();
            foreach ([['PUT', '/api/customers/' . $setup['customer'], ['customerType' => 'company', 'companyName' => 'Fremd']],
                ['POST', '/api/customers/' . $setup['customer'] . '/archive', ['archived' => true]], ['POST', '/api/customers/' . $setup['customer'] . '/copy', []],
                ['POST', '/api/customers', ['customerType' => 'company', 'companyName' => 'Alt GmbH']],
                ['POST', '/api/master-data/suppliers', ['name' => 'Alt KG']], ['PUT', '/api/master-data/suppliers/' . $setup['supplier'], ['name' => 'Überschrieben']],
                ['POST', '/api/master-data/suppliers/' . $setup['supplier'] . '/archive', ['archived' => true]],
                ['POST', '/api/purchase-orders/suppliers', ['name' => 'Schnell GmbH']]] as [$method, $path, $body]) {
                $this->assertTrue(in_array($this->send($app, $method, $path, $body)->status, [403, 404], true), $method . ' ' . $path);
            }
            $this->assertSame($before, (string) $pdo->query("SELECT group_concat(id || version, ',') FROM contacts")->fetchColumn(), 'Keine Kontaktänderung.');
            $this->assertSame($roles, (string) $pdo->query("SELECT (SELECT group_concat(id || active, ',') FROM customers) || '/' || (SELECT group_concat(id || active, ',') FROM suppliers)")->fetchColumn(), 'Keine Rollenänderung.');
        });
    }

    public function testSupplierImportIsRejectedExportAndArticleReferencesRemain(): void
    {
        $this->withApplication(function (Application $app, PDO $pdo): void {
            $this->login('office');
            $setup = $this->setupPartners($app);
            $vcard = (string) $pdo->query('SELECT vcard FROM contacts WHERE id = ' . $pdo->quote($setup['supplierContact']))->fetchColumn();
            $document = static fn (string $scope, array $items): array => ['format' => 'calight-master-data', 'schemaVersion' => 1, 'scope' => $scope, 'items' => $items];
            // Lieferanten-JSON-Import (verlustbehaftet, ohne Versionsprüfung) ist entfernt: verständliche Ablehnung.
            $rejected = $this->post($app, '/api/master-data/import/suppliers', $document('suppliers', [['id' => $setup['supplier'], 'name' => 'Überschrieben', 'active' => true]]));
            $this->assertSame(422, $rejected->status, $rejected->body);
            $this->assertTrue(str_contains($rejected->body, 'Kontaktverwaltung'), 'Hinweis auf die Kontaktverwaltung.');
            $this->assertSame(422, $this->post($app, '/api/master-data/import/suppliers', $document('suppliers', [['id' => \App\Support\Uuid::v4(), 'name' => 'Neu KG', 'active' => true]]))->status);
            $this->assertSame($vcard, (string) $pdo->query('SELECT vcard FROM contacts WHERE id = ' . $pdo->quote($setup['supplierContact']))->fetchColumn(), 'Lieferant unverändert.');
            $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM contacts WHERE display_name = 'Neu KG'")->fetchColumn(), 'Kein neuer Kontakt.');

            // Export bleibt (Nummer, Name, Anschrift der Rolle).
            $export = $app->handle($this->get('/api/master-data/export/suppliers'));
            $this->assertSame(200, $export->status);
            $items = json_decode($export->body, true, flags: JSON_THROW_ON_ERROR)['items'];
            $exported = array_values(array_filter($items, static fn (array $item): bool => $item['id'] === $setup['supplier']))[0] ?? null;
            $this->assertSame(['Lieferwerk KG', 'Tübingen'], [$exported['name'] ?? null, $exported['city'] ?? null]);

            // Artikelimport mit vorhandener Lieferantenreferenz bleibt möglich.
            $article = ['id' => \App\Support\Uuid::v4(), 'articleNumber' => 'A-1', 'name' => 'Kabel', 'calculationType' => 'material', 'unit' => 'm', 'costPrice' => '1.00',
                'markupPercent' => '10.00', 'supplierId' => $setup['supplier'], 'supplierArticleNumber' => 'L-77', 'active' => true];
            $imported = $this->post($app, '/api/master-data/import/cost-items', $document('cost-items', [$article]));
            $this->assertSame(200, $imported->status, $imported->body);
            $this->assertSame($setup['supplier'], (string) $pdo->query('SELECT supplier_id FROM cost_items WHERE id = ' . $pdo->quote($article['id']))->fetchColumn());
        });
    }

    public function testQuickCreateFromContactPersonPreselectsOnlyUnambiguousOrganization(): void
    {
        $this->withApplication(function (Application $app, PDO $pdo): void {
            $this->login('office');
            $setup = $this->setupPartners($app);
            // Erika ist Ansprechpartnerin genau einer Organisation mit aktiver Kundenrolle.
            $html = $app->handle($this->get('/contacts/' . $setup['person']))->body;
            $expected = htmlspecialchars('/offers?' . http_build_query(['new' => '1', 'partner' => $setup['customer']]), ENT_QUOTES);
            $this->assertTrue(str_contains($html, $expected) && str_contains($html, htmlspecialchars('person=' . $setup['person'], ENT_QUOTES)), 'Organisation und Ansprechpartner vorausgewählt.');
            $this->assertTrue(!str_contains($html, '/purchase-orders?new=1'), 'Keine Bestellung ohne Lieferantenrolle der Organisation.');

            // Zweite Organisation mit Kundenrolle: mehrdeutig, keine Vermutung.
            $second = $this->data($this->post($app, '/api/contacts', ['card' => ['kind' => 'org', 'organization' => 'Zweite Bau AG'], 'customer_role' => true]))['id'];
            $this->assertSame(201, $this->post($app, '/api/contacts/' . $second . '/relations', ['person_id' => $setup['person'], 'function' => 'Bauleitung'])->status);
            $html = $app->handle($this->get('/contacts/' . $setup['person']))->body;
            $this->assertTrue(!str_contains($html, '/offers?new=1') && !str_contains($html, '/orders?new=1'), 'Mehrdeutig: keine Schnellanlage mit Vorauswahl.');
        });
    }

    public function testEndedRelationIsNotRevivedByEditing(): void
    {
        $this->withApplication(function (Application $app, PDO $pdo): void {
            $this->login('office');
            $setup = $this->setupPartners($app);
            $relation = (string) $pdo->query('SELECT id FROM contact_relations WHERE person_contact_id = ' . $pdo->quote($setup['person']))->fetchColumn();
            $base = "/api/contacts/{$setup['customerContact']}/relations/{$relation}";
            $this->assertSame(200, $this->send($app, 'PUT', $base, ['function' => 'Einkauf'])->status);
            $row = $pdo->query('SELECT function, is_primary FROM contact_relations WHERE id = ' . $pdo->quote($relation))->fetch(PDO::FETCH_ASSOC);
            $this->assertSame(['Einkauf', 1], [$row['function'], (int) $row['is_primary']], 'Hauptansprechpartner bleibt ohne Angabe erhalten.');
            $this->assertSame(200, $this->post($app, $base . '/end', [])->status);
            $this->assertSame(200, $this->post($app, $base . '/end', [])->status, 'Erneutes Beenden ist folgenlos.');
            $this->assertSame(409, $this->send($app, 'PUT', $base, ['function' => 'Wieder da', 'primary' => true])->status, 'Beendete Beziehung wird nicht still reaktiviert.');
            $this->assertTrue($pdo->query('SELECT ended_at FROM contact_relations WHERE id = ' . $pdo->quote($relation))->fetchColumn() !== null);
        });
    }

    /**
     * Kunde (Organisation) mit Ansprechpartnerin und zwei Anschriften, Lieferant mit
     * Ansprechpartner, beendete Kundenrolle, Kontakt ohne Rolle.
     *
     * @return array<string,string>
     */
    private function setupPartners(Application $app): array
    {
        $customerContact = $this->data($this->post($app, '/api/contacts', ['card' => ['kind' => 'org', 'organization' => 'Muster Bau GmbH',
            'emails' => [['value' => 'info@muster.test', 'type' => 'work', 'pref' => true]], 'phones' => [['value' => '0711 4711', 'type' => 'work', 'pref' => true]],
            'addresses' => [['purpose' => 'invoice', 'street' => 'Werkstraße', 'house_number' => '12', 'postal_code' => '71139', 'city' => 'Ehningen', 'main' => true],
                ['purpose' => 'site', 'extension' => 'c/o Bauamt', 'street' => 'Bauweg', 'house_number' => '3', 'postal_code' => '70000', 'city' => 'Stuttgart']]],
            'customer_role' => true]))['id'];
        $person = $this->createPerson($app, $customerContact, 'Erika', 'Muster', 'Bauleitung', true, '0170 555');
        $supplierContact = $this->data($this->post($app, '/api/contacts', ['card' => ['kind' => 'org', 'organization' => 'Lieferwerk KG',
            'addresses' => [['purpose' => 'other', 'extension' => 'Halle B', 'street' => 'Industriestraße', 'house_number' => '5', 'postal_code' => '72000', 'city' => 'Tübingen', 'main' => true]]],
            'supplier_role' => true]))['id'];
        $supplierPerson = $this->createPerson($app, $supplierContact, 'Paul', 'Lager', 'Innendienst');
        $endedContact = $this->data($this->post($app, '/api/contacts', ['card' => ['kind' => 'org', 'organization' => 'Beendet Muster AG'], 'customer_role' => true]))['id'];
        $this->post($app, "/api/contacts/{$endedContact}/customer-role/end", []);
        $this->post($app, '/api/contacts', ['card' => ['kind' => 'org', 'organization' => 'Ohne Rolle Muster OHG']]);
        $role = fn (string $contact, string $type): string => (string) $this->data($app->handle($this->get('/api/contacts/' . $contact)))[$type]['id'];
        return ['customer' => $role($customerContact, 'customer'), 'customerContact' => $customerContact, 'person' => $person,
            'supplier' => $role($supplierContact, 'supplier'), 'supplierContact' => $supplierContact, 'supplierPerson' => $supplierPerson,
            'ended' => $role($endedContact, 'customer')];
    }

    private function createPerson(Application $app, string $target, string $given, string $family, string $function, bool $primary = false, string $mobile = ''): string
    {
        $response = $this->post($app, '/api/contacts', ['card' => ['kind' => 'individual', 'given_name' => $given, 'family_name' => $family,
            'phones' => $mobile !== '' ? [['value' => $mobile, 'type' => 'cell', 'pref' => true]] : []],
            'relate_to' => $target, 'relation_function' => $function, 'relation_primary' => $primary]);
        $this->assertSame(201, $response->status, $response->body);
        return (string) $this->data($response)['id'];
    }

    private function addressKey(PDO $pdo, string $contactId, string $purpose): string
    {
        foreach ((new BusinessPartnerInfo($pdo))->addresses($contactId) as $address) {
            if ($address['purpose'] === $purpose) {
                return (string) $address['key'];
            }
        }
        return '';
    }

    private function offerService(PDO $pdo, string $tmp): OfferService
    {
        $validator = new OfferValidator();
        $calculator = new OfferCalculator(new PriceCalculator());
        return new OfferService($pdo, new ObjectLookupRepository($pdo), new OfferRepository($pdo), new OfferJsonStore($tmp . '/offers', $validator), $calculator,
            new NumberRangeRepository($pdo), new OfferPdfService($pdo, new DocumentSettingsRepository($pdo), $validator, $calculator));
    }

    /** @return array<string,mixed> */
    private function data(Response $response): array
    {
        $decoded = json_decode($response->body, true);
        $this->assertTrue(is_array($decoded) && array_key_exists('data', $decoded), 'Antwort ohne data: ' . $response->status . ' ' . $response->body);
        return $decoded['data'];
    }

    /** @param array<string,mixed> $body */
    private function post(Application $app, string $path, array $body): Response
    {
        return $this->send($app, 'POST', $path, $body);
    }

    /** @param array<string,mixed> $body */
    private function send(Application $app, string $method, string $path, array $body): Response
    {
        return $app->handle(new Request($method, $path, [], [], ['x-csrf-token' => 'token', 'content-type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR)));
    }

    /** @param array<string,string> $query */
    private function get(string $path, array $query = []): Request
    {
        return new Request('GET', $path, $query, [], [], '');
    }

    private function login(string $role): void
    {
        $_SESSION = ['user' => ['id' => 'u-' . $role, 'username' => $role . '-test', 'displayName' => $role, 'role' => $role, 'sessionVersion' => 1], 'csrf_token' => 'token'];
    }

    private function withApplication(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-contact-picker-' . bin2hex(random_bytes(6));
        foreach (['database', 'offers', 'documents', 'backups'] as $directory) {
            mkdir($tmp . '/' . $directory, 0770, true);
        }
        try {
            $config = new Config($tmp . '/database/app.sqlite', $tmp . '/offers', $tmp . '/documents', 'calight_test', false, 'Europe/Berlin', '', $tmp . '/backups');
            $pdo = ConnectionFactory::create($config->databasePath);
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            foreach (['technician', 'office'] as $role) {
                $pdo->prepare("INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES(:id,:name,'hash',:name,:role,1,'2026-11-01T00:00:00Z','2026-11-01T00:00:00Z')")
                    ->execute(['id' => 'u-' . $role, 'name' => $role . '-test', 'role' => $role]);
            }
            $test((new Bootstrap($config, $pdo))->application(dirname(__DIR__, 2)), $pdo, $tmp);
        } finally {
            $_SESSION = [];
            $pdo = null;
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($tmp);
        }
    }
}
