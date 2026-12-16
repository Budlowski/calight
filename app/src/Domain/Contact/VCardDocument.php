<?php

declare(strict_types=1);

namespace App\Domain\Contact;

use Sabre\VObject\Component\VCard;
use Sabre\VObject\ParseException;
use Sabre\VObject\Property;
use Sabre\VObject\Reader;
use Throwable;

/**
 * Adapter um sabre/vobject für genau eine vCard (docs/CONTACTS_CONCEPT.md, Abschnitt 5).
 *
 * Die vCard ist führend und bleibt vollständig erhalten – einschließlich Fotos, unbekannter
 * Eigenschaften, Parameter und Gruppen. Änderungen werden gezielt auf das geparste Original
 * angewendet („Bearbeiten statt Neuschreiben“); alles, was Calight nicht kennt, wird unverändert
 * mitserialisiert. Indexwerte (Anzeigename, Suche, bevorzugte Werte) werden nur abgeleitet.
 *
 * Calight-eigene Angaben an Anschriften stehen in Parametern, die andere Programme ignorieren:
 * - X-CALIGHT-PURPOSE: invoice | site | other (Zweck einer Anschrift),
 * - X-CALIGHT-LABEL: Bezeichnung einer weiteren Anschrift (z. B. „Baustelle Nord“),
 * - X-CALIGHT-ID: stabile ID einer weiteren Anschrift (bei der Übernahme die bisherige ID),
 * - X-CALIGHT-HOUSE-NUMBER: Hausnummer; die Straßenkomponente enthält „Straße Hausnummer“.
 * Die Hauptanschrift ist die Anschrift mit Kennzeichnung PREF; alle übrigen sind weitere Anschriften.
 */
final class VCardDocument
{
    public const MAX_BYTES = 10_485_760;
    public const KIND_INDIVIDUAL = 'individual';
    public const KIND_ORG = 'org';
    public const ADDRESS_PURPOSES = ['invoice', 'site', 'other'];
    private const PRODID = '-//Calight//Kontakte//DE';

    private function __construct(private VCard $card)
    {
    }

    /** Liest eine vorhandene vCard (fehlertolerant) und prüft die Grundvoraussetzungen. */
    public static function parse(string $data): self
    {
        if (strlen($data) > self::MAX_BYTES) {
            throw new ContactValidationException(['Die vCard ist größer als 10 MiB.']);
        }
        try {
            $document = Reader::read($data, Reader::OPTION_FORGIVING);
        } catch (ParseException|Throwable) {
            throw new ContactValidationException(['Die vCard konnte nicht gelesen werden.']);
        }
        if (!$document instanceof VCard) {
            throw new ContactValidationException(['Die Daten enthalten keine vCard.']);
        }
        $card = new self($document);
        if (!in_array($card->version(), ['3.0', '4.0'], true)) {
            throw new ContactValidationException(['Nur vCards der Versionen 3.0 und 4.0 werden unterstützt.']);
        }
        return $card;
    }

    /** Neue lokale vCard 4.0 mit UID urn:uuid:<Kontakt-ID>. */
    public static function create(string $contactId, string $kind): self
    {
        if (!in_array($kind, [self::KIND_INDIVIDUAL, self::KIND_ORG], true)) {
            throw new ContactValidationException(['Ungültige Kontaktart.']);
        }
        $card = new VCard(['VERSION' => '4.0', 'PRODID' => self::PRODID, 'UID' => 'urn:uuid:' . $contactId], false);
        $document = new self($card);
        $document->setKind($kind);
        return $document;
    }

    public function serialize(): string
    {
        return $this->card->serialize();
    }

    public function version(): string
    {
        return trim((string) ($this->card->VERSION ?? ''));
    }

    public function uid(): string
    {
        return trim((string) ($this->card->UID ?? ''));
    }

    /**
     * Kontaktart: vCard 4.0 KIND; vCard 3.0 über das Apple-Kennzeichen oder die Heuristik
     * „kein Name, aber Organisation“. Gruppen und Orte werden nicht unterstützt.
     */
    public function kind(): string
    {
        $kind = strtolower(trim((string) ($this->card->KIND ?? '')));
        if ($kind === '') {
            $kind = strtolower(trim((string) ($this->card->{'X-ADDRESSBOOKSERVER-KIND'} ?? '')));
        }
        if ($kind === self::KIND_ORG || $kind === self::KIND_INDIVIDUAL) {
            return $kind;
        }
        if ($kind !== '') {
            throw new ContactValidationException(['Kontaktgruppen und Orte werden nicht unterstützt.']);
        }
        [, $given, $family] = $this->personName();
        return $given === '' && $family === '' && $this->organization() !== '' ? self::KIND_ORG : self::KIND_INDIVIDUAL;
    }

    public function setKind(string $kind): void
    {
        if (!in_array($kind, [self::KIND_INDIVIDUAL, self::KIND_ORG], true)) {
            throw new ContactValidationException(['Ungültige Kontaktart.']);
        }
        if ($this->version() === '4.0') {
            $this->card->remove('KIND');
            $this->card->add('KIND', $kind);
            return;
        }
        $this->card->remove('X-ADDRESSBOOKSERVER-KIND');
        if ($kind === self::KIND_ORG) {
            $this->card->add('X-ADDRESSBOOKSERVER-KIND', 'org');
        }
    }

    // ---------------------------------------------------------------------
    // Lesen
    // ---------------------------------------------------------------------

    public function formattedName(): string
    {
        return $this->clean((string) ($this->card->FN ?? ''));
    }

    /** @return array{0:string,1:string,2:string} [Anrede/Präfix, Vorname, Nachname] */
    public function personName(): array
    {
        $n = $this->card->N ?? null;
        if (!$n instanceof Property) {
            return ['', '', ''];
        }
        $parts = $this->parts($n, 5);
        return [$parts[3], $parts[1], $parts[0]];
    }

    /** Erste Organisation (erste ORG-Komponente). */
    public function organization(): string
    {
        $org = $this->card->ORG ?? null;
        return $org instanceof Property ? $this->parts($org, 1)[0] : '';
    }

    public function title(): string
    {
        return $this->clean((string) ($this->card->TITLE ?? ''));
    }

    public function note(): string
    {
        return trim(str_replace("\r", '', (string) ($this->card->NOTE ?? '')));
    }

    /** Bevorzugte E-Mail-Adresse. */
    public function email(): string
    {
        $property = $this->preferredOf($this->card->select('EMAIL'));
        return $property === null ? '' : $this->clean((string) $property->getValue());
    }

    /** Bevorzugte Telefonnummer ohne Mobil- und Faxnummern (Festnetz/allgemein). */
    public function phone(): string
    {
        $property = $this->preferredOf($this->telephones(false));
        return $property === null ? '' : $this->telephoneValue($property);
    }

    /** Bevorzugte Mobilnummer. */
    public function mobile(): string
    {
        $property = $this->preferredOf($this->telephones(true));
        return $property === null ? '' : $this->telephoneValue($property);
    }

    public function website(): string
    {
        $property = $this->preferredOf($this->card->select('URL'));
        return $property === null ? '' : $this->clean((string) $property->getValue());
    }

    /**
     * Hauptanschrift (mit PREF gekennzeichnet).
     *
     * @return array{street:string,house_number:string,postal_code:string,city:string,country:string}|null
     */
    public function mainAddress(): ?array
    {
        foreach ($this->card->select('ADR') as $address) {
            if ($this->isPreferred($address)) {
                return $this->addressValues($address);
            }
        }
        return null;
    }

    /**
     * Weitere Anschriften in vCard-Reihenfolge.
     *
     * @return list<array{id:string,address_type:string,label:string,street:string,house_number:string,postal_code:string,city:string,country:string}>
     */
    public function additionalAddresses(): array
    {
        $result = [];
        foreach ($this->card->select('ADR') as $address) {
            if ($this->isPreferred($address)) {
                continue;
            }
            $purpose = strtolower($this->parameter($address, 'X-CALIGHT-PURPOSE'));
            $result[] = [
                'id' => $this->parameter($address, 'X-CALIGHT-ID'),
                'address_type' => in_array($purpose, self::ADDRESS_PURPOSES, true) ? $purpose : 'other',
                'label' => $this->parameter($address, 'X-CALIGHT-LABEL'),
            ] + $this->addressValues($address);
        }
        return $result;
    }

    /** @return list<string> */
    public function categories(): array
    {
        $values = [];
        foreach ($this->card->select('CATEGORIES') as $property) {
            foreach ($property->getParts() as $part) {
                $part = $this->clean(is_array($part) ? implode(',', $part) : (string) $part);
                if ($part !== '') {
                    $values[] = $part;
                }
            }
        }
        return $values;
    }

    /**
     * Abgeleitete Index- und Anzeigewerte für die Spalten von `contacts`.
     *
     * @return array{kind:string,vcard_version:string,uid:string,display_name:string,sort_name:string,organization:string,search_text:string,primary_email:string,primary_phone:string,primary_postal_code:string,primary_city:string}
     */
    public function index(): array
    {
        $kind = $this->kind();
        [, $given, $family] = $this->personName();
        $organization = $this->organization();
        $display = $this->displayName();
        $sort = $kind === self::KIND_INDIVIDUAL && $family !== ''
            ? trim($family . ($given !== '' ? ', ' . $given : ''))
            : $display;
        $main = $this->mainAddress() ?? ($this->additionalAddresses()[0] ?? null);

        $search = [$display, $given, $family, $organization];
        foreach ($this->card->select('EMAIL') as $email) {
            $search[] = (string) $email->getValue();
        }
        foreach ($this->card->select('TEL') as $telephone) {
            $value = $this->telephoneValue($telephone);
            $search[] = $value;
            $search[] = preg_replace('/\D+/', '', $value) ?? '';
        }
        foreach ($this->card->select('ADR') as $address) {
            $values = $this->addressValues($address);
            $search[] = $values['postal_code'];
            $search[] = $values['city'];
            $search[] = $values['street'];
        }
        foreach ($this->categories() as $category) {
            $search[] = $category;
        }
        $searchText = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', implode(' ', array_filter($search, static fn (string $v): bool => trim($v) !== '')))), 'UTF-8');

        return [
            'kind' => $kind,
            'vcard_version' => $this->version(),
            'uid' => $this->uid(),
            'display_name' => $display,
            'sort_name' => $sort !== '' ? $sort : $display,
            'organization' => $organization,
            'search_text' => $searchText,
            'primary_email' => $this->email(),
            'primary_phone' => $this->phone() !== '' ? $this->phone() : $this->mobile(),
            'primary_postal_code' => $main['postal_code'] ?? '',
            'primary_city' => $main['city'] ?? '',
        ];
    }

    /** Anzeigename: FN, sonst aus Organisation oder Name abgeleitet. */
    public function displayName(): string
    {
        $formatted = $this->formattedName();
        if ($formatted !== '') {
            return $formatted;
        }
        [, $given, $family] = $this->personName();
        $name = trim($given . ' ' . $family);
        return $this->kind() === self::KIND_ORG && $this->organization() !== '' ? $this->organization() : ($name !== '' ? $name : $this->organization());
    }

    /**
     * Prüfung für Speicherung und Migration (P4): Version, UID, Anzeigename, Art und die
     * Fehlerprüfung der Bibliothek (Stufe 3 = Fehler).
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = [];
        if (!in_array($this->version(), ['3.0', '4.0'], true)) {
            $problems[] = 'Nicht unterstützte vCard-Version.';
        }
        if ($this->uid() === '') {
            $problems[] = 'UID fehlt.';
        }
        if ($this->formattedName() === '') {
            $problems[] = 'Anzeigename (FN) fehlt.';
        }
        try {
            $this->kind();
        } catch (ContactValidationException $exception) {
            $problems = [...$problems, ...$exception->errors];
        }
        foreach ($this->card->validate() as $warning) {
            if ((int) ($warning['level'] ?? 0) >= 3) {
                $problems[] = 'vCard-Fehler: ' . (string) ($warning['message'] ?? '');
            }
        }
        return $problems;
    }

    // ---------------------------------------------------------------------
    // Gezielte Änderungen (nur betroffene Eigenschaften, alles andere bleibt)
    // ---------------------------------------------------------------------

    public function setFormattedName(string $name): void
    {
        $name = $this->clean($name);
        if ($name === '') {
            throw new ContactValidationException(['Der Anzeigename ist erforderlich.']);
        }
        $this->setSingle('FN', $name);
    }

    /** Setzt Präfix, Vor- und Nachname in N; weitere Namen und Suffix bleiben erhalten. */
    public function setPersonName(string $prefix, string $given, string $family): void
    {
        $prefix = $this->clean($prefix);
        $given = $this->clean($given);
        $family = $this->clean($family);
        $existing = $this->card->N ?? null;
        if ($existing instanceof Property) {
            $parts = $this->parts($existing, 5);
            $parts[0] = $family;
            $parts[1] = $given;
            $parts[3] = $prefix;
            if (implode('', $parts) === '' && $this->version() === '4.0') {
                $this->card->remove($existing);
                return;
            }
            $existing->setParts($parts);
            return;
        }
        if ($prefix === '' && $given === '' && $family === '' && $this->version() === '4.0') {
            return;
        }
        $this->card->add('N', [$family, $given, '', $prefix, '']);
    }

    /** Setzt die erste Organisation; Abteilungen und weitere ORG bleiben erhalten. */
    public function setOrganization(string $name): void
    {
        $name = $this->clean($name);
        $existing = $this->card->ORG ?? null;
        if ($existing instanceof Property) {
            if ($name === '') {
                $this->card->remove($existing);
                return;
            }
            $parts = $this->parts($existing, 1);
            $parts[0] = $name;
            $existing->setParts($parts);
            return;
        }
        if ($name !== '') {
            $this->card->add('ORG', [$name]);
        }
    }

    public function setTitle(string $title): void
    {
        $this->setFirstOf($this->card->select('TITLE'), 'TITLE', $this->clean($title), []);
    }

    public function setNote(string $note): void
    {
        $this->setFirstOf($this->card->select('NOTE'), 'NOTE', trim(str_replace("\r", '', $note)), []);
    }

    /** @param list<string> $types z. B. ['work'] */
    public function setEmail(string $email, array $types): void
    {
        $this->setFirstOf($this->preferredFirst($this->card->select('EMAIL')), 'EMAIL', $this->clean($email), $this->typeParameters($types, true));
    }

    /** @param list<string> $types z. B. ['work', 'voice'] */
    public function setPhone(string $phone, array $types): void
    {
        $this->setFirstOf($this->preferredFirst($this->telephones(false)), 'TEL', $this->clean($phone), $this->typeParameters($types, true));
    }

    public function setMobile(string $mobile): void
    {
        $this->setFirstOf($this->preferredFirst($this->telephones(true)), 'TEL', $this->clean($mobile), $this->typeParameters(['cell'], false));
    }

    public function setWebsite(string $url): void
    {
        $this->setFirstOf($this->preferredFirst($this->card->select('URL')), 'URL', $this->clean($url), []);
    }

    /**
     * Ersetzt alle Anschriften. Hauptanschrift mit PREF und Zweck „invoice“, weitere Anschriften
     * mit Zweck, Bezeichnung und stabiler ID in der übergebenen Reihenfolge.
     *
     * @param array{street:string,house_number:string,postal_code:string,city:string,country:string}|null $main
     * @param list<array{id:string,address_type:string,label:string,street:string,house_number:string,postal_code:string,city:string,country:string}> $additional
     */
    public function replaceAddresses(?array $main, array $additional, string $type): void
    {
        $this->card->remove('ADR');
        if ($main !== null && self::hasAddress($main)) {
            $property = $this->addAddress($main, $type);
            if ($this->version() === '4.0') {
                $property['PREF'] = '1';
            } else {
                $property['TYPE'] = [strtoupper($type), 'PREF'];
            }
            $property['X-CALIGHT-PURPOSE'] = 'invoice';
        }
        foreach ($additional as $address) {
            $purpose = in_array($address['address_type'], self::ADDRESS_PURPOSES, true) ? $address['address_type'] : 'other';
            $property = $this->addAddress($address, $type);
            $property['X-CALIGHT-PURPOSE'] = $purpose;
            if ($this->clean($address['label']) !== '') {
                $property['X-CALIGHT-LABEL'] = $this->clean($address['label']);
            }
            if ($address['id'] !== '') {
                $property['X-CALIGHT-ID'] = $address['id'];
            }
        }
    }

    /** @param array<string,string> $address */
    public static function hasAddress(array $address): bool
    {
        foreach (['street', 'house_number', 'postal_code', 'city', 'country'] as $key) {
            if (trim((string) ($address[$key] ?? '')) !== '') {
                return true;
            }
        }
        return false;
    }

    /** Prüfsumme der serialisierten vCard. */
    public static function sha256(string $vcard): string
    {
        return hash('sha256', $vcard);
    }

    // ---------------------------------------------------------------------

    /**
     * @param array{street:string,house_number:string,postal_code:string,city:string,country:string} $address
     */
    private function addAddress(array $address, string $type): Property
    {
        $houseNumber = $this->clean($address['house_number']);
        $street = trim($this->clean($address['street']) . ($houseNumber !== '' ? ' ' . $houseNumber : ''));
        $property = $this->card->add('ADR', ['', '', $street, $this->clean($address['city']), '', $this->clean($address['postal_code']), $this->clean($address['country'])]);
        assert($property instanceof Property);
        $property['TYPE'] = $this->version() === '4.0' ? strtolower($type) : strtoupper($type);
        if ($houseNumber !== '') {
            $property['X-CALIGHT-HOUSE-NUMBER'] = $houseNumber;
        }
        return $property;
    }

    /** @return array{street:string,house_number:string,postal_code:string,city:string,country:string} */
    private function addressValues(Property $address): array
    {
        $parts = $this->parts($address, 7);
        $street = $parts[2];
        $houseNumber = $this->parameter($address, 'X-CALIGHT-HOUSE-NUMBER');
        if ($houseNumber !== '' && str_ends_with($street, ' ' . $houseNumber)) {
            $street = substr($street, 0, -strlen(' ' . $houseNumber));
        } elseif ($houseNumber !== '' && $street === $houseNumber) {
            $street = '';
        } else {
            $houseNumber = '';
        }
        return ['street' => $street, 'house_number' => $houseNumber, 'postal_code' => $parts[5], 'city' => $parts[3], 'country' => $parts[6]];
    }

    /** @return list<Property> */
    private function telephones(bool $mobile): array
    {
        $result = [];
        foreach ($this->card->select('TEL') as $telephone) {
            $types = $this->types($telephone);
            if (in_array('fax', $types, true)) {
                continue;
            }
            if (in_array('cell', $types, true) === $mobile) {
                $result[] = $telephone;
            }
        }
        return $result;
    }

    private function telephoneValue(Property $telephone): string
    {
        $value = $this->clean((string) $telephone->getValue());
        return str_starts_with(strtolower($value), 'tel:') ? substr($value, 4) : $value;
    }

    /** @return list<string> kleingeschriebene TYPE-Werte */
    private function types(Property $property): array
    {
        $type = $property['TYPE'] ?? null;
        if ($type === null) {
            return [];
        }
        $values = [];
        foreach ($type->getParts() as $part) {
            foreach (explode(',', (string) $part) as $value) {
                $values[] = strtolower(trim($value));
            }
        }
        return $values;
    }

    private function isPreferred(Property $property): bool
    {
        if (isset($property['PREF'])) {
            return true;
        }
        return in_array('pref', $this->types($property), true);
    }

    /** @param list<Property> $properties */
    private function preferredOf(array $properties): ?Property
    {
        return $this->preferredFirst($properties)[0] ?? null;
    }

    /**
     * Bevorzugte Werte zuerst (PREF-Rang 1–100 bzw. TYPE=PREF), sonst Originalreihenfolge.
     *
     * @param list<Property> $properties
     * @return list<Property>
     */
    private function preferredFirst(array $properties): array
    {
        $ranked = [];
        foreach (array_values($properties) as $index => $property) {
            $rank = 101;
            if (isset($property['PREF'])) {
                $rank = max(1, min(100, (int) (string) $property['PREF']));
            } elseif (in_array('pref', $this->types($property), true)) {
                $rank = 1;
            }
            $ranked[] = [$rank, $index, $property];
        }
        usort($ranked, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        return array_map(static fn (array $entry): Property => $entry[2], $ranked);
    }

    /**
     * Ändert den ersten Wert in place (Parameter bleiben), entfernt ihn bei leerem Wert oder legt
     * ihn mit den angegebenen Parametern neu an.
     *
     * @param list<Property> $candidates
     * @param array<string,string|list<string>> $parameters
     */
    private function setFirstOf(array $candidates, string $name, string $value, array $parameters): void
    {
        $existing = $candidates[0] ?? null;
        if ($existing !== null) {
            if ($value === '') {
                $this->card->remove($existing);
                return;
            }
            if ((string) $existing->getValue() !== $value) {
                $existing->setValue($value);
                if ($name === 'TEL' && isset($existing['VALUE']) && strtolower((string) $existing['VALUE']) === 'uri') {
                    $existing->setValue('tel:' . $value);
                }
            }
            return;
        }
        if ($value !== '') {
            $this->card->add($name, $value, $parameters);
        }
    }

    private function setSingle(string $name, string $value): void
    {
        $existing = $this->card->select($name);
        $first = array_shift($existing);
        foreach ($existing as $duplicate) {
            $this->card->remove($duplicate);
        }
        if ($first instanceof Property) {
            $first->setValue($value);
            return;
        }
        $this->card->add($name, $value);
    }

    /**
     * @param list<string> $types
     * @return array<string,string|list<string>>
     */
    private function typeParameters(array $types, bool $preferred): array
    {
        if ($this->version() === '4.0') {
            $parameters = $types === [] ? [] : ['TYPE' => count($types) === 1 ? $types[0] : $types];
            if ($preferred) {
                $parameters['PREF'] = '1';
            }
            return $parameters;
        }
        $upper = array_map('strtoupper', $types);
        if ($preferred) {
            $upper[] = 'PREF';
        }
        return $upper === [] ? [] : ['TYPE' => count($upper) === 1 ? $upper[0] : $upper];
    }

    /** @return list<string> mindestens $minimum bereinigte Komponenten */
    private function parts(Property $property, int $minimum): array
    {
        $parts = array_map(
            fn (mixed $part): string => $this->clean(is_array($part) ? implode(',', $part) : (string) $part),
            array_values($property->getParts()),
        );
        return array_pad($parts, $minimum, '');
    }

    private function parameter(Property $property, string $name): string
    {
        $parameter = $property[$name] ?? null;
        return $parameter === null ? '' : $this->clean((string) $parameter);
    }

    private function clean(string $value): string
    {
        return trim(str_replace(["\r", "\n"], ' ', $value));
    }
}
