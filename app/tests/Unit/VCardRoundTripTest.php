<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Domain\Contact\VCardDocument;
use App\Tests\TestCase;

/**
 * Phase 4.4.3: Der Editor baut immer auf der Original-vCard auf. Speichern ohne Änderung darf
 * keine Eigenschaft, Gruppe, Kennzeichnung, Reihenfolge oder PREF-Angabe verändern; eine einzelne
 * Änderung betrifft nur die zugehörige Eigenschaft.
 */
final class VCardRoundTripTest extends TestCase
{
    private const PHOTO = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    public function testUnchangedEditorRoundTripKeepsEveryLine(): void
    {
        foreach ($this->fixtures() as $name => $raw) {
            $original = VCardDocument::parse($raw);
            $edited = VCardDocument::parse($raw);
            $edited->applyEditable($this->payload($edited->editable()));
            $this->assertSame($this->lines($original->serialize()), $this->lines($edited->serialize()), 'Unverändert gespeichert: ' . $name);
        }
    }

    public function testSingleChangeTouchesOnlyItsProperty(): void
    {
        $raw = $this->fixtures()['apple-3.0'];
        $card = VCardDocument::parse($raw);
        $data = $this->payload($card->editable());
        $data['note'] = 'Neue Notiz';
        $card->applyEditable($data);
        $before = $this->lines(VCardDocument::parse($raw)->serialize());
        $after = $this->lines($card->serialize());
        $this->assertSame(['NOTE:Neue Notiz'], array_values(array_diff($after, $before)), 'Nur die Notiz ist neu.');
        $this->assertSame([], array_values(array_filter(array_diff($before, $after), static fn (string $line): bool => !str_starts_with($line, 'NOTE'))), 'Nichts anderes entfernt.');
        foreach (['ITEM1.', 'X-ABLABEL', 'X-APPLE-UNKNOWN', self::PHOTO, 'apple-1'] as $needle) {
            $this->assertTrue(str_contains(strtoupper(implode("\n", $after)), strtoupper($needle)), 'Erhalten: ' . $needle);
        }

        // Wechsel des bevorzugten Werts: nur die PREF-Kennzeichnungen der Telefonnummern ändern sich.
        $card = VCardDocument::parse($raw);
        $data = $this->payload($card->editable());
        $data['phones'] = array_map(static fn (array $row, int $i): array => ['pref' => $i === 1] + $row, $data['phones'], array_keys($data['phones']));
        $card->applyEditable($data);
        $changed = array_values(array_diff($this->lines($card->serialize()), $before));
        $this->assertTrue($changed !== [] && array_filter($changed, static fn (string $line): bool => !str_contains($line, 'TEL')) === [], 'Nur Telefonzeilen geändert.');
    }

    public function testDuplicatesAndMultiplePreferencesStayUntouched(): void
    {
        $raw = $this->fixtures()['duplicates-4.0'];
        $card = VCardDocument::parse($raw);
        $editable = $card->editable();
        $this->assertSame(1, count(array_filter($editable['emails'], static fn (array $row): bool => $row['pref'])), 'Genau ein Hauptwert in der Editorsicht.');
        $this->assertTrue($editable['emails'][1]['pref'], 'PREF=1 vor PREF=2.');
        $card->applyEditable($this->payload($editable));
        $this->assertSame($this->lines(VCardDocument::parse($raw)->serialize()), $this->lines($card->serialize()), 'Dubletten und PREF-Ränge bleiben.');
    }

    public function testCreateInVersion30AndConversion(): void
    {
        $card = VCardDocument::create('6f0d3c8e-1b2a-4c5d-8e9f-0a1b2c3d4e5f', VCardDocument::KIND_INDIVIDUAL, '3.0');
        $card->applyEditable(['kind' => 'individual', 'given_name' => 'Eva', 'family_name' => 'Drei', 'emails' => [['value' => 'eva@example.org', 'type' => 'work', 'pref' => true]]]);
        $this->assertSame('3.0', $card->version());
        $this->assertTrue(str_contains($card->serialize(), "VERSION:3.0\r\n") && str_contains($card->serialize(), 'eva@example.org'), 'vCard 3.0 angelegt.');
        $this->assertThrows(\App\Domain\Contact\ContactValidationException::class, fn () => VCardDocument::create('6f0d3c8e-1b2a-4c5d-8e9f-0a1b2c3d4e5f', 'individual', '2.1'));

        $four = VCardDocument::parse($this->fixtures()['plain-4.0']);
        $three = $four->convertedTo('3.0');
        $this->assertSame(['3.0', $four->uid()], [$three->version(), $three->uid()], 'Umwandlung behält die UID.');
        $this->assertTrue(str_contains($three->serialize(), 'X-CUSTOM:bleibt'), 'Unbekannte Eigenschaften nach Umwandlung erhalten.');
    }

    /** @return array<string,string> */
    private function fixtures(): array
    {
        $photo = 'PHOTO;ENCODING=b;TYPE=PNG:' . self::PHOTO;
        return [
            'apple-3.0' => "BEGIN:VCARD\r\nVERSION:3.0\r\nPRODID:-//Apple Inc.//iPhone OS 17.0//EN\r\nN:Becker;Anna;;;\r\nFN:Anna Becker\r\nORG:Muster GmbH;\r\n"
                . "item1.TEL;type=pref:+49 30 1\r\nitem1.X-ABLabel:_\$!<Assistant>!\$_\r\nTEL;type=CELL;type=VOICE:+49 170 2\r\n"
                . "EMAIL;type=INTERNET;type=WORK:anna@firma.de\r\nitem2.ADR;type=WORK:;;Hauptstr. 1;Berlin;;10115;Deutschland\r\nitem2.X-ABADR:de\r\n"
                . "NOTE:Alte Notiz\r\nX-APPLE-UNKNOWN;X-P=1:bleibt\r\n{$photo}\r\nCATEGORIES:Kunde,VIP\r\nUID:apple-1\r\nEND:VCARD\r\n",
            'duplicates-4.0' => "BEGIN:VCARD\r\nVERSION:4.0\r\nUID:urn:uuid:dup-1\r\nFN:Doppelt\r\nN:Doppelt;;;;\r\n"
                . "EMAIL;PREF=2:zwei@example.org\r\nEMAIL;PREF=1:eins@example.org\r\nEMAIL:eins@example.org\r\nTEL:+49 30 9\r\nTEL:+49 30 9\r\n"
                . "ADR:;;Weg 2;Hamburg;;20095;\r\nURL:https://example.org\r\nX-VENDOR-ID:42\r\nEND:VCARD\r\n",
            'plain-4.0' => "BEGIN:VCARD\r\nVERSION:4.0\r\nUID:urn:uuid:plain-1\r\nKIND:individual\r\nFN:Paul Plan\r\nN:Plan;Paul\r\nTEL;VALUE=uri:tel:+49 89 1\r\n"
                . "X-CUSTOM:bleibt\r\nEND:VCARD\r\n",
            'org-4.0' => "BEGIN:VCARD\r\nVERSION:4.0\r\nUID:urn:uuid:org-1\r\nFN:Firma\r\nORG:Firma\r\nKIND:org\r\nADR;TYPE=work;PREF=1:;;A 1;Köln;;50667;\r\n"
                . "ADR;TYPE=home:;;B 2;Bonn;;53111;\r\nEND:VCARD\r\n",
        ];
    }

    /**
     * Was der Editor (contacts.js cardPayload) für eine unveränderte Editorsicht sendet.
     *
     * @param array<string,mixed> $editable
     * @return array<string,mixed>
     */
    private function payload(array $editable): array
    {
        $payload = $editable;
        unset($payload['other_properties']);
        return $payload;
    }

    /** Entfaltete Zeilen in Originalreihenfolge. @return list<string> */
    private function lines(string $vcard): array
    {
        return array_values(array_filter(explode("\r\n", str_replace("\r\n ", '', $vcard)), static fn (string $line): bool => $line !== ''));
    }
}
