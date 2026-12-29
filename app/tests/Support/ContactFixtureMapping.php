<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Domain\Contact\VCardDocument;

/**
 * Abbildung des früheren Kunden-/Lieferanten-/Ansprechpartnerformats auf vCards.
 *
 * Nur für Testdaten (tests/TestCase.php): Tests beschreiben Kunden, Ansprechpartner und Lieferanten im
 * früheren Spaltenformat. Die frühere Datenübernahme ist entfallen. Kein Schreibweg für bestehende Kontakte:
 * replaceAddresses() ersetzt alle Anschriften und ist nur für neu erzeugte vCards gedacht.
 */
final class ContactFixtureMapping
{
    /**
     * Kontaktdaten eines Kunden auf die vCard anwenden. Firmen sind Organisationen (FN = ORG =
     * Firmenname, optional zusätzlich N), Privatkunden Personen (N/FN, optional ORG).
     *
     * @param array<string,mixed> $data
     * @param list<array<string,mixed>> $addresses
     */
    public static function applyCustomer(VCardDocument $card, array $data, array $addresses, ?string $formattedName = null): void
    {
        $company = $data['customer_type'] === 'company';
        $type = $company ? 'work' : 'home';
        $card->setPersonName('', (string) $data['first_name'], (string) $data['last_name']);
        $card->setOrganization((string) $data['company_name']);
        $card->setFormattedName($formattedName ?? ($company ? (string) $data['company_name'] : trim($data['first_name'] . ' ' . $data['last_name'])));
        $card->setEmail((string) $data['email'], [$type]);
        $card->setPhone((string) $data['phone'], [$type, 'voice']);
        $card->setWebsite((string) $data['website']);
        $card->replaceAddresses(self::address($data), array_map(static fn (array $row): array => [
            'id' => (string) $row['id'], 'address_type' => (string) $row['address_type'], 'label' => (string) $row['label'],
        ] + self::address($row), $addresses), $type);
    }

    /** @param array<string,mixed> $data */
    public static function applySupplier(VCardDocument $card, array $data, ?string $formattedName = null): void
    {
        $card->setFormattedName($formattedName ?? (string) $data['name']);
        $card->setOrganization((string) $data['name']);
        // Lieferantenanschrift ist eine Geschäftsanschrift (TYPE=work), keine Rechnungsadresse.
        $card->replaceAddresses(self::address($data), [], 'work', '');
    }

    /** @param array<string,mixed> $row */
    public static function applyPerson(VCardDocument $card, array $row, bool $new, ?string $formattedName = null): void
    {
        $first = (string) $row['first_name'];
        $last = (string) $row['last_name'];
        $card->setPersonName((string) $row['salutation'], $first, $last);
        $name = trim($first . ' ' . $last);
        $card->setFormattedName($formattedName ?? ($name !== '' ? $name : ((string) $row['function'] !== '' ? (string) $row['function'] : 'Ansprechpartner')));
        $card->setEmail((string) $row['email'], ['work']);
        $card->setPhone((string) $row['phone'], ['work', 'voice']);
        $card->setMobile((string) $row['mobile']);
        if ($new) {
            // Die Funktion gehört zur Beziehung; TITLE wird nur bei der Anlage vorbelegt.
            $card->setTitle((string) $row['function']);
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array{street:string,house_number:string,postal_code:string,city:string,country:string}
     */
    private static function address(array $row): array
    {
        return [
            'street' => (string) ($row['street'] ?? ''), 'house_number' => (string) ($row['house_number'] ?? ''),
            'postal_code' => (string) ($row['postal_code'] ?? ''), 'city' => (string) ($row['city'] ?? ''),
            'country' => (string) ($row['country'] ?? ''),
        ];
    }
}
