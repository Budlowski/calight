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
}
