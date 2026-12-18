<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Domain\Contact\ContactValidationException;
use App\Domain\Contact\VCardDocument;
use App\Tests\TestCase;

/**
 * vCard-Adapter (sabre/vobject): verlustfreie gezielte Änderungen, Index, Kontaktarten,
 * vCard 3.0/4.0 und Grenzen (docs/CONTACTS_CONCEPT.md, Abschnitte 4.1–4.4).
 */
final class VCardDocumentTest extends TestCase
{
    public function testCreateWritesLocalVCard4WithStableUid(): void
    {
        $card = VCardDocument::create('2b1f0c1e-0000-4000-8000-000000000001', VCardDocument::KIND_ORG);
        $card->setFormattedName('Muster GmbH');
        $card->setOrganization('Muster GmbH');
        $card->replaceAddresses(['street' => 'Hauptstraße', 'house_number' => '5', 'postal_code' => '71101', 'city' => 'Schönaich', 'country' => 'Deutschland'], [
            ['id' => 'a1', 'address_type' => 'site', 'label' => 'Lager; Nord', 'street' => 'Weg', 'house_number' => '', 'postal_code' => '', 'city' => 'Ehningen', 'country' => ''],
        ], 'work');
        $again = VCardDocument::parse($card->serialize());
        $this->assertSame(['4.0', 'urn:uuid:2b1f0c1e-0000-4000-8000-000000000001', 'org', 'Muster GmbH'], [$again->version(), $again->uid(), $again->kind(), $again->displayName()]);
        $this->assertSame(['street' => 'Hauptstraße', 'house_number' => '5', 'postal_code' => '71101', 'city' => 'Schönaich', 'country' => 'Deutschland'], $again->mainAddress());
        $additional = $again->additionalAddresses();
        $this->assertSame(['a1', 'site', 'Lager; Nord', 'Weg', 'Ehningen'], [$additional[0]['id'], $additional[0]['address_type'], $additional[0]['label'], $additional[0]['street'], $additional[0]['city']]);
        $index = $again->index();
        $this->assertSame(['71101', 'Schönaich', 'Muster GmbH'], [$index['primary_postal_code'], $index['primary_city'], $index['sort_name']]);
        $this->assertSame([], $again->problems());
    }

    public function testDepartmentAndInitials(): void
    {
        $card = VCardDocument::parse("BEGIN:VCARD\r\nVERSION:3.0\r\nUID:d-1\r\nN:Tester;Max;;;\r\nFN:Max Peter Tester\r\nORG:Muster GmbH;Vertrieb;Innendienst\r\nEND:VCARD\r\n");
        $this->assertSame(['Muster GmbH', 'Vertrieb'], [$card->organization(), $card->department()]);
        $card->setDepartment('Einkauf');
        $this->assertTrue(str_contains($card->serialize(), 'ORG:Muster GmbH;Einkauf;Innendienst'), 'Weitere ORG-Komponenten bleiben erhalten.');
        $card->setDepartment('');
        $this->assertSame('', VCardDocument::parse($card->serialize())->department());
        $card->setOrganization('Neu AG');
        $this->assertSame('Neu AG', VCardDocument::parse($card->serialize())->organization(), 'Organisation bleibt getrennt von der Abteilung.');
        // Initialen: erstes und letztes Wort, gleiche Regel wie im Browser (CalightContacts.initials).
        $this->assertSame(['MT', 'EM', '?', 'Ä'], [VCardDocument::initials('Max Peter Tester'), VCardDocument::initials('erika muster'), VCardDocument::initials(' '), VCardDocument::initials('Ärger')]);
        $this->assertSame('MG', VCardDocument::initials('Müller & Söhne GmbH'));
    }

    public function testTargetedChangesPreserveUnknownProperties(): void
    {
        $source = "BEGIN:VCARD\r\nVERSION:3.0\r\nPRODID:-//Apple Inc.//iOS//EN\r\nUID:apple-123\r\nN:Klein;Eva;;Dr.;\r\nFN:Dr. Eva Klein\r\n"
            . "item1.EMAIL;TYPE=INTERNET:eva@example.com\r\nitem1.X-ABLabel:Privat\r\nX-SOCIALPROFILE;TYPE=twitter:x.com/eva\r\n"
            . "NOTE;ENCODING=QUOTED-PRINTABLE:Gr=C3=BC=C3=9Fe\r\nPHOTO;ENCODING=b;TYPE=JPEG:/9j/4AAQSkZJRgABAQ==\r\nCATEGORIES:Kunde,Bau\r\nEND:VCARD\r\n";
        $card = VCardDocument::parse($source);
        $this->assertSame(['3.0', 'individual', ['Dr.', 'Eva', 'Klein'], ['Kunde', 'Bau']], [$card->version(), $card->kind(), $card->personName(), $card->categories()]);
        $card->setPhone('0711 1', ['work', 'voice']);
        $serialized = $card->serialize();
        foreach (['X-SOCIALPROFILE', 'PHOTO', 'item1.X-ABLabel', 'UID:apple-123', 'VERSION:3.0'] as $kept) {
            $this->assertTrue(stripos($serialized, $kept) !== false, $kept . ' bleibt erhalten.');
        }
        $again = VCardDocument::parse($serialized);
        $this->assertSame(['eva@example.com', '0711 1', 'Dr. Eva Klein'], [$again->email(), $again->phone(), $again->displayName()]);
        $this->assertTrue(str_contains($again->index()['search_text'], '07111'), 'Telefonnummer auch ohne Leerzeichen suchbar.');
    }

    public function testKindDetectionAndUnsupportedCards(): void
    {
        $org = VCardDocument::parse("BEGIN:VCARD\r\nVERSION:3.0\r\nUID:x\r\nFN:Firma\r\nORG:Firma\r\nX-ADDRESSBOOKSERVER-KIND:org\r\nEND:VCARD\r\n");
        $this->assertSame('org', $org->kind());
        $heuristic = VCardDocument::parse("BEGIN:VCARD\r\nVERSION:3.0\r\nUID:y\r\nFN:Nur Firma\r\nORG:Nur Firma\r\nEND:VCARD\r\n");
        $this->assertSame('org', $heuristic->kind(), 'Ohne Namen, aber mit Organisation.');
        $group = VCardDocument::parse("BEGIN:VCARD\r\nVERSION:4.0\r\nUID:z\r\nFN:Gruppe\r\nKIND:group\r\nEND:VCARD\r\n");
        $this->assertThrows(ContactValidationException::class, fn () => $group->kind());
        $this->assertTrue($group->problems() !== []);
        $this->assertThrows(ContactValidationException::class, fn () => VCardDocument::parse("BEGIN:VCARD\r\nVERSION:2.1\r\nFN:Alt\r\nEND:VCARD\r\n"));
        $this->assertThrows(ContactValidationException::class, fn () => VCardDocument::parse('kein vcard'));
        $this->assertThrows(ContactValidationException::class, fn () => VCardDocument::parse(str_repeat('x', 10 * 1024 * 1024 + 1)));
        $this->assertThrows(ContactValidationException::class, fn () => VCardDocument::create('id', 'group'));
        $missing = VCardDocument::parse("BEGIN:VCARD\r\nVERSION:4.0\r\nN:;;;;\r\nEND:VCARD\r\n");
        $this->assertTrue(count($missing->problems()) >= 2, 'UID und FN fehlen.');
    }

    public function testSerializationIsByteStableWithoutChanges(): void
    {
        $card = VCardDocument::create('2b1f0c1e-0000-4000-8000-000000000002', VCardDocument::KIND_INDIVIDUAL);
        $card->setPersonName('Frau', 'Erika', 'Beispiel');
        $card->setFormattedName('Erika Beispiel');
        $first = $card->serialize();
        $parsed = VCardDocument::parse($first);
        $this->assertSame($first, $parsed->serialize());
        $parsed->setFormattedName('Erika Beispiel');
        $this->assertSame(VCardDocument::sha256($first), VCardDocument::sha256($parsed->serialize()), 'Gleiche Werte ändern die vCard nicht.');
        $this->assertSame('Beispiel, Erika', $parsed->index()['sort_name']);
    }

    public function testRemovingGroupedValueDropsItsLabelOnly(): void
    {
        $source = "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:apple-9\r\nN:Klein;Eva;;;\r\nFN:Eva Klein\r\n"
            . "item1.EMAIL;TYPE=INTERNET:alt@example.com\r\nitem1.X-ABLabel:Alt\r\nitem2.EMAIL;TYPE=INTERNET:neu@example.com\r\nitem2.X-ABLabel:Neu\r\n"
            . "X-CUSTOM:bleibt\r\nEND:VCARD\r\n";
        $card = VCardDocument::parse($source);
        $data = $card->editable();
        $data['emails'] = array_values(array_filter($data['emails'], static fn (array $row): bool => $row['value'] === 'neu@example.com'));
        $card->applyEditable($data);
        $serialized = $card->serialize();
        $this->assertTrue(!str_contains($serialized, 'alt@example.com') && stripos($serialized, 'X-ABLabel:Alt') === false, 'Gelöschter Wert ohne verwaiste Bezeichnung.');
        $this->assertTrue(stripos($serialized, 'item2.X-ABLabel:Neu') !== false && stripos($serialized, 'neu@example.com') !== false && stripos($serialized, 'X-CUSTOM:bleibt') !== false, 'Andere Gruppen und eigene Felder bleiben.');
    }

    public function testAddressTypesMapHomeWorkAndLegacyPurposes(): void
    {
        $source = "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:adr-1\r\nN:Klein;Eva;;;\r\nFN:Eva Klein\r\n"
            . "ADR;TYPE=WORK,PREF:;;Hauptstr. 1;Ort;;11111;\r\n"
            . "item1.ADR;TYPE=HOME:;;Heimweg 2;Ort;;22222;\r\nitem1.X-ABLabel:Zuhause\r\n"
            . "ADR;X-CALIGHT-PURPOSE=invoice:;;Rechnungsweg 3;Ort;;33333;\r\n"
            . "ADR;X-CALIGHT-PURPOSE=site:;;Baustelle 4;Ort;;44444;\r\n"
            . "ADR;TYPE=X-LAGER:;;Lager 5;Ort;;55555;\r\nEND:VCARD\r\n";
        $card = VCardDocument::parse($source);
        $types = array_map(static fn (array $a): string => $a['purpose'], $card->editable()['addresses']);
        $this->assertSame(['work', 'home', 'billing', 'site', 'other'], $types, 'HOME=Privat, WORK=Geschäftlich, Altwert invoice=Rechnung, Baustelle bleibt.');
        $this->assertTrue($card->editable()['addresses'][0]['main'], 'Hauptanschrift über PREF, unabhängig vom Typ.');
        $unchanged = VCardDocument::parse($source);
        $unchanged->applyEditable($unchanged->editable());
        $this->assertSame(VCardDocument::parse($source)->serialize(), $unchanged->serialize(), 'Speichern ohne Typänderung verändert fremde Anschriften nicht.');
    }

    public function testBillingAndDeliveryWrittenPerVersion(): void
    {
        $v3 = VCardDocument::parse("BEGIN:VCARD\r\nVERSION:3.0\r\nUID:adr-2\r\nFN:Firma\r\nORG:Firma\r\n"
            . "item1.ADR;TYPE=WORK,PREF,X-EIGEN:;;Weg 1;Ort;;11111;\r\nitem1.X-ABLabel:Zentrale\r\nEND:VCARD\r\n");
        $data = $v3->editable();
        $data['addresses'][0]['purpose'] = 'billing';
        $v3->applyEditable($data);
        $out = $v3->serialize();
        $this->assertTrue(stripos($out, 'X-CALIGHT-PURPOSE=billing') !== false && stripos($out, 'WORK') === false, 'vCard 3.0: Rechnungsadresse über Calight-Parameter, WORK entfällt.');
        $this->assertTrue(stripos($out, 'PREF') !== false && stripos($out, 'X-EIGEN') !== false && stripos($out, 'item1.X-ABLabel:Zentrale') !== false, 'PREF, unbekannte Typen und Gruppen bleiben.');
        $this->assertSame('billing', VCardDocument::parse($out)->editable()['addresses'][0]['purpose']);

        $v4 = VCardDocument::create('2b1f0c1e-0000-4000-8000-000000000009', VCardDocument::KIND_ORG);
        $v4->setFormattedName('Firma');
        $v4->applyEditable(['addresses' => [
            ['purpose' => 'delivery', 'street' => 'Liefer', 'house_number' => '1', 'postal_code' => '1', 'city' => 'O', 'country' => '', 'main' => true],
            ['purpose' => 'work', 'street' => 'Büro', 'house_number' => '2', 'postal_code' => '2', 'city' => 'O', 'country' => ''],
        ]] + $v4->editable());
        $out4 = $v4->serialize();
        $this->assertTrue(stripos($out4, 'TYPE=delivery') !== false && stripos($out4, 'X-CALIGHT-PURPOSE') === false, 'vCard 4.0: Lieferadresse nach RFC 9554 als TYPE.');
        $this->assertSame(['delivery', 'work'], array_map(static fn (array $a): string => $a['purpose'], VCardDocument::parse($out4)->editable()['addresses']));
    }

    public function testCombinedPhoneTypesStayCompatible(): void
    {
        $source = "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:tel-1\r\nFN:Eva Klein\r\nN:Klein;Eva;;;\r\n"
            . "TEL;TYPE=WORK,CELL,PREF:0170 1\r\nTEL;TYPE=HOME,VOICE:0711 2\r\nitem1.TEL;TYPE=IPHONE:0170 3\r\nitem1.X-ABLabel:Dienst\r\n"
            . "TEL;TYPE=WORK,FAX:0711 4\r\nTEL;TYPE=HOME,FAX:0711 5\r\nTEL;TYPE=X-EIGEN:0711 6\r\nEND:VCARD\r\n";
        $card = VCardDocument::parse($source);
        $types = array_map(static fn (array $p): string => $p['type'], $card->editable()['phones']);
        $this->assertSame(['work_cell', 'home', 'cell', 'work_fax', 'home_fax', 'other'], $types);
        $before = $card->serialize();
        $card->applyEditable($card->editable());
        $this->assertSame($before, $card->serialize(), 'Ohne Typwechsel keine Änderung.');
        $data = $card->editable();
        $data['phones'][1]['type'] = 'home_cell';
        $data['phones'][2]['type'] = 'work';
        $card->applyEditable($data);
        $out = $card->serialize();
        $this->assertTrue(stripos($out, 'TYPE=VOICE,HOME,CELL:0711 2') !== false, 'VOICE bleibt, HOME,CELL ergänzt: ' . $out);
        $this->assertTrue(stripos($out, 'item1.TEL;TYPE=WORK:0170 3') !== false && stripos($out, 'item1.X-ABLabel:Dienst') !== false, 'Label bleibt.');
        $this->assertTrue(stripos($out, 'TYPE=WORK,CELL,PREF:0170 1') !== false, 'Unveränderte Werte mit PREF bleiben.');
        $this->assertSame('Geschäftlich mobil', VCardDocument::TYPE_LABELS[VCardDocument::phoneType(['work', 'cell'])]);
    }

    public function testBusinessCommunicationNeverReturnsPrivateOrFax(): void
    {
        // Private Werte sind bevorzugt: dürfen trotzdem nie an Monteure gehen; Fax nie als Rufnummer.
        $card = VCardDocument::parse("BEGIN:VCARD\r\nVERSION:3.0\r\nUID:b-1\r\nFN:Eva Klein\r\nN:Klein;Eva;;;\r\n"
            . "TEL;TYPE=HOME,CELL,PREF:0170 9\r\nTEL;TYPE=HOME,VOICE,PREF:0711 9\r\nTEL;TYPE=WORK,FAX:0711 4\r\nTEL;TYPE=CELL:0171 2\r\n"
            . "TEL;TYPE=WORK,CELL:0172 1\r\nTEL:0711 3\r\nTEL;TYPE=WORK:0711 1\r\n"
            . "EMAIL;TYPE=HOME,PREF:eva@privat.test\r\nEMAIL:eva@sonst.test\r\nEMAIL;TYPE=WORK:eva@firma.test\r\nEND:VCARD\r\n");
        $this->assertSame(['phone' => '0711 1', 'mobile' => '0172 1', 'email' => 'eva@firma.test'], $card->businessCommunication(), 'Geschäftlich zuerst.');
        $this->assertSame('0170 9', $card->mobile(), 'Büroansicht unverändert (bevorzugt).');

        $untyped = VCardDocument::parse("BEGIN:VCARD\r\nVERSION:3.0\r\nUID:b-2\r\nFN:Max\r\nN:;Max;;;\r\n"
            . "TEL;TYPE=HOME:0711 9\r\nTEL;TYPE=FAX:0711 8\r\nTEL;TYPE=CELL:0171 2\r\nTEL:0711 3\r\nEMAIL;TYPE=HOME:max@privat.test\r\nEND:VCARD\r\n");
        $this->assertSame(['phone' => '0711 3', 'mobile' => '0171 2', 'email' => ''], $untyped->businessCommunication(), 'Nicht ausdrücklich private Werte; private E-Mail nie.');

        $private = VCardDocument::parse("BEGIN:VCARD\r\nVERSION:3.0\r\nUID:b-3\r\nFN:Privat\r\nN:;Privat;;;\r\nTEL;TYPE=HOME,CELL:0170 9\r\nTEL;TYPE=HOME,FAX:0711 5\r\nEND:VCARD\r\n");
        $this->assertSame(['phone' => '', 'mobile' => '', 'email' => ''], $private->businessCommunication());
    }
}
