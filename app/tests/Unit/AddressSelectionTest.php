<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Application\BusinessPartnerInfo;
use App\Tests\TestCase;

/** Anschriftenvorschlag für Vorgänge (docs/CONTACTS_CONCEPT.md, Abschnitt 28). */
final class AddressSelectionTest extends TestCase
{
    public function testOffersPreferBillingAndFallBackToMain(): void
    {
        $work = ['key' => 'a', 'purpose' => 'work', 'main' => true];
        $billing = ['key' => 'b', 'purpose' => 'billing', 'main' => false];
        $home = ['key' => 'c', 'purpose' => 'home', 'main' => false];
        $this->assertSame('b', BusinessPartnerInfo::chooseAddress([$work, $billing], '')['key'], 'Rechnungsadresse vor Hauptanschrift.');
        $this->assertSame('a', BusinessPartnerInfo::chooseAddress([$home, $work], '')['key'], 'Ohne Rechnungsadresse: Hauptanschrift, Geschäftlich gilt nicht als Rechnung.');
        $this->assertSame('c', BusinessPartnerInfo::chooseAddress([$work, $billing, $home], 'c')['key'], 'Manuelle Auswahl bleibt.');
    }

    public function testPurchaseOrdersPreferBusinessAddress(): void
    {
        $home = ['key' => 'h', 'purpose' => 'home', 'main' => true];
        $work = ['key' => 'w', 'purpose' => 'work', 'main' => false];
        $this->assertSame('w', BusinessPartnerInfo::chooseAddress([$home, $work], '', ['work'])['key']);
        $this->assertSame('h', BusinessPartnerInfo::chooseAddress([$home], '', ['work'])['key']);
    }

    /** Phase 5.2.1: Rechnungsanschrift für neue Abrechnungen; Lieferadressen nie automatisch. */
    public function testBillingAddressNeverSilentlyUsesDeliveryAddress(): void
    {
        $delivery = ['key' => 'd', 'purpose' => 'delivery', 'main' => true];
        $billing = ['key' => 'b', 'purpose' => 'billing', 'main' => false];
        $work = ['key' => 'w', 'purpose' => 'work', 'main' => false];
        $home = ['key' => 'h', 'purpose' => 'home', 'main' => true];
        $other = ['key' => 'o', 'purpose' => 'other', 'main' => false];
        $pick = static fn (array $addresses, string $key = ''): array => BusinessPartnerInfo::billingAddress($addresses, $key);
        $this->assertSame(['b', 'suggested'], [$pick([$delivery, $work, $billing])['address']['key'], $pick([$delivery, $work, $billing])['status']], 'Rechnungsadresse zuerst.');
        $this->assertSame('w', $pick([$delivery, $home, $work])['address']['key'], 'Dann Geschäftsanschrift.');
        $this->assertSame('h', $pick([$delivery, $other, $home])['address']['key'], 'Dann sonstige Hauptanschrift.');
        $this->assertSame('o', $pick([$delivery, $other])['address']['key'], 'Dann sonstige Anschrift, nie die Lieferadresse.');
        $this->assertSame([null, 'delivery_only'], [$pick([$delivery])['address'], $pick([$delivery])['status']], 'Nur Lieferadresse: bewusste Auswahl nötig.');
        $this->assertSame(['d', 'selected'], [$pick([$delivery, $billing], 'd')['address']['key'], $pick([$delivery, $billing], 'd')['status']], 'Ausdrücklich gewählt (z. B. am Auftrag).');
        $this->assertSame(['b', 'missing'], [$pick([$delivery, $billing], 'weg')['address']['key'], $pick([$delivery, $billing], 'weg')['status']], 'Entfernte Anschrift wird erkannt.');
        $this->assertSame([null, 'none'], [$pick([])['address'], $pick([])['status']]);
    }
}
