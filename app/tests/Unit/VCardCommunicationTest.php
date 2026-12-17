<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Domain\Contact\VCardDocument;
use App\Tests\TestCase;

/** Doppelte und bevorzugte Kommunikationsdaten: nur Anzeige zusammenführen, Original unverändert. */
final class VCardCommunicationTest extends TestCase
{
    private static function card(string $version, string $body): VCardDocument
    {
        return VCardDocument::parse("BEGIN:VCARD\r\nVERSION:{$version}\r\nUID:t-1\r\nFN:Max Muster\r\n{$body}END:VCARD\r\n");
    }

    public function testDuplicatePhonesWithDifferentTypesAreMergedForDisplayOnly(): void
    {
        $source = "TEL;TYPE=HOME:07031 12345\r\nTEL;TYPE=HOME,VOICE:07031 12345\r\nTEL;TYPE=CELL,PREF:+49 170 111\r\nTEL;TYPE=CAR:0049170111\r\n"
            . "EMAIL;TYPE=INTERNET:Max@Example.de\r\nEMAIL;TYPE=INTERNET,WORK:max@example.de\r\nTEL;TYPE=FAX:07031 9\r\n";
        $card = self::card('3.0', $source);
        $raw = $card->serialize();
        $phones = $card->communication()['phones'];
        $this->assertSame(['+49 170 111', '07031 12345', '07031 9'], array_column($phones, 'value'));
        $this->assertTrue($phones[0]['pref'] && in_array('car', $phones[0]['types'], true) && in_array('cell', $phones[0]['types'], true));
        $this->assertTrue($phones[2]['fax']);
        $this->assertSame(1, count($card->communication()['emails']), 'E-Mail ohne Groß-/Kleinschreibung zusammengeführt.');
        $this->assertSame('+49 170 111', $card->primaryPhone());
        $this->assertSame('+49 170 111', $card->index()['primary_phone']);
        $this->assertSame('07031 12345', $card->phone(), 'Festnetz ohne Wiederholung der Mobilnummer.');
        $this->assertSame($raw, $card->serialize(), 'Original-vCard bleibt unverändert.');
    }

    public function testPreferenceRankInVCard4AndGroupedLabels(): void
    {
        $card = self::card('4.0', "TEL;TYPE=work;PREF=2:0711 2\r\nitem1.TEL:0711 1\r\nitem1.TEL;PREF=1:0711 1\r\nitem2.EMAIL:b@x.de\r\nitem2.X-ABLABEL:_\$!<Other>!\$_\r\nEMAIL;PREF=1:a@x.de\r\n");
        $communication = $card->communication();
        $this->assertSame(['0711 1', '0711 2'], array_column($communication['phones'], 'value'));
        $this->assertSame(['a@x.de', 'b@x.de'], array_column($communication['emails'], 'value'));
        $this->assertSame('Other', $communication['emails'][1]['label']);
        $this->assertSame('a@x.de', $card->index()['primary_email']);
    }

    public function testSortNameFromFormattedNameWithoutN(): void
    {
        $this->assertSame('Muster, Max', self::card('3.0', '')->index()['sort_name']);
        $this->assertSame('Muster, Max', self::card('3.0', "N:Muster;Max;;;\r\n")->index()['sort_name']);
    }

    public function testPhoneKeyNormalizesPrefixes(): void
    {
        $this->assertSame(VCardDocument::phoneKey('+49 (170) 111'), VCardDocument::phoneKey('0049170111'));
    }
}
