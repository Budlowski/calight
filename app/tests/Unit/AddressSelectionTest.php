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
}
