<?php

declare(strict_types=1);

namespace App\Domain\Contact;

use Sabre\VObject\Component\VCard;
use Sabre\VObject\Document;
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
 * - X-CALIGHT-PURPOSE: Adresstyp, nur wo der Standard ihn nicht ausdrücken kann (vCard 3.0:
 *   billing | delivery; bisherige Baustellen: site). Ältere Werte: invoice = billing, other.
 *   Sonst gilt TYPE: work = Geschäftlich, home = Privat, billing/delivery (RFC 9554, vCard 4.0).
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
    /** Bisherige Zweckwerte (Übernahme und Altformular, siehe additionalAddresses()). */
    public const ADDRESS_PURPOSES = ['invoice', 'site', 'other'];
    /** Adresstypen ab Phase 4.5 (Editor, Auswahl in Vorgängen); site nur für bestehende Baustellen. */
    public const ADDRESS_TYPES = ['work', 'home', 'billing', 'delivery', 'other'];
    private const ADDRESS_TYPE_TOKENS = ['work', 'home', 'billing', 'delivery'];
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

    /**
     * Neue vCard mit UID urn:uuid:<Kontakt-ID>: lokal immer 4.0, in externen Büchern die Version des
     * Adressbuchs (3.0, wenn der Server 4.0 nicht ausdrücklich unterstützt).
     */
    public static function create(string $contactId, string $kind, string $version = '4.0'): self
    {
        if (!in_array($kind, [self::KIND_INDIVIDUAL, self::KIND_ORG], true)) {
            throw new ContactValidationException(['Ungültige Kontaktart.']);
        }
        if (!in_array($version, ['3.0', '4.0'], true)) {
            throw new ContactValidationException(['Nur vCards der Versionen 3.0 und 4.0 werden unterstützt.']);
        }
        $card = new VCard(['VERSION' => $version, 'PRODID' => self::PRODID, 'UID' => 'urn:uuid:' . $contactId], false);
        $document = new self($card);
        $document->setKind($kind);
        return $document;
    }

    public function serialize(): string
    {
        return $this->card->serialize();
    }

    /**
     * Eigenständige Kopie mit neuer UID (Kontakt kopieren; die Quelle bleibt unverändert).
     */
    public function copyFor(string $contactId): self
    {
        $card = clone $this->card;
        $card->remove('UID');
        $card->add('UID', 'urn:uuid:' . $contactId);
        $card->remove('REV');
        return new self($card);
    }

    /**
     * Fassung in einer anderen vCard-Version (nur beim ausdrücklichen Verschieben in ein externes
     * Buch, das die bisherige Version nicht unterstützt; Konzept 5.2). Nicht abbildbare Parameter
     * können dabei verloren gehen.
     */
    public function convertedTo(string $version): self
    {
        if ($version === $this->version()) {
            return $this;
        }
        $target = match ($version) {
            '3.0' => Document::VCARD30,
            '4.0' => Document::VCARD40,
            default => throw new ContactValidationException(['Nur vCards der Versionen 3.0 und 4.0 werden unterstützt.']),
        };
        $converted = $this->card->convert($target);
        if (!$converted instanceof VCard) {
            throw new ContactValidationException(['Die vCard konnte nicht umgewandelt werden.']);
        }
        return new self($converted);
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

    /** Abteilung: zweite ORG-Komponente (vCard „Organisation;Abteilung“). */
    public function department(): string
    {
        $org = $this->card->ORG ?? null;
        return $org instanceof Property ? $this->parts($org, 2)[1] : '';
    }

    /**
     * Initialen für Platzhalter-Avatare: erster Buchstabe des ersten und des letzten Worts des
     * Anzeigenamens (gleiche Regel wie CalightContacts.initials im Browser).
     */
    public static function initials(string $name): string
    {
        $words = array_values(array_filter(preg_split('/\s+/u', trim($name)) ?: [], static fn (string $w): bool => preg_match('/[\p{L}\p{N}]/u', $w) === 1));
        if ($words === []) {
            return '?';
        }
        $first = mb_substr($words[0], 0, 1);
        $last = count($words) > 1 ? mb_substr($words[count($words) - 1], 0, 1) : '';
        return mb_strtoupper($first . $last, 'UTF-8');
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
        return $this->primaryEmail();
    }

    /**
     * Bevorzugte Telefonnummer ohne Mobil- und Faxnummern (Festnetz/allgemein). Eine Nummer, die
     * zugleich als Mobilnummer geführt wird (z. B. TYPE=CAR mit gleicher Nummer), wird nicht doppelt geliefert.
     */
    public function phone(): string
    {
        $mobile = self::phoneKey($this->mobile());
        foreach ($this->preferredFirst($this->telephones(false)) as $property) {
            $value = $this->telephoneValue($property);
            if (self::phoneKey($value) !== '' && self::phoneKey($value) !== $mobile) {
                return $value;
            }
        }
        return '';
    }

    /**
     * Geschäftliche Kommunikationsdaten für Personen ohne allgemeinen Kontaktzugriff (Monteure in
     * ihren Aufträgen): ausdrücklich private Werte (TYPE=HOME) und Faxnummern werden nie geliefert,
     * auch wenn sie bevorzugt sind. Rangfolge: geschäftlich vor nicht typisiert (z. B. Mobil),
     * innerhalb gleicher Stufe nach Bevorzugung bzw. Reihenfolge.
     *
     * @return array{phone:string,mobile:string,email:string}
     */
    public function businessCommunication(): array
    {
        $best = static function (array $candidates): string {
            usort($candidates, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            return $candidates[0][2] ?? '';
        };
        $mobiles = [];
        $phones = [];
        foreach ($this->preferredFirst(array_values($this->card->select('TEL'))) as $index => $property) {
            $value = $this->telephoneValue($property);
            if ($value === '') {
                continue;
            }
            $types = $this->types($property);
            if (in_array('home', $types, true)) {
                continue; // auch kombiniert (WORK,HOME) gilt der Wert als privat
            }
            match (self::phoneType($types)) {
                'work_cell' => $mobiles[] = [0, $index, $value],
                'cell' => $mobiles[] = [1, $index, $value],
                'work' => $phones[] = [0, $index, $value],
                'other' => $phones[] = [1, $index, $value],
                default => null, // Fax (fax, work_fax) ist nie Anrufziel
            };
        }
        $emails = [];
        foreach ($this->preferredFirst(array_values($this->card->select('EMAIL'))) as $index => $property) {
            $value = $this->clean((string) $property->getValue());
            $type = $this->knownType($property, self::EMAIL_TYPES);
            if ($value !== '' && !in_array('home', $this->types($property), true)) {
                $emails[] = [$type === 'work' ? 0 : 1, $index, $value];
            }
        }
        $mobile = $best($mobiles);
        $phone = $best(array_values(array_filter($phones, static fn (array $c): bool => self::phoneKey($c[2]) !== self::phoneKey($mobile))));
        return ['phone' => $phone, 'mobile' => $mobile, 'email' => $best($emails)];
    }

    /** Bevorzugte Mobilnummer. */
    public function mobile(): string
    {
        $property = $this->preferredOf($this->telephones(true));
        return $property === null ? '' : $this->telephoneValue($property);
    }

    /**
     * Kommunikationsdaten für die Anzeige (zentral für Listen, Karten, Detail, Schnellaktionen
     * und mobile Ansichten): gleiche Nummern bzw. Adressen werden zusammengefasst (Typen vereinigt,
     * bevorzugt, wenn eine Fassung bevorzugt ist), Reihenfolge nach PREF-Rang (vCard 4.0
     * PREF=1..100, vCard 3.0 TYPE=pref), sonst Originalreihenfolge. Gruppierte Eigenschaften
     * übernehmen ihr X-ABLABEL. Die vCard selbst bleibt unverändert.
     *
     * @return array{phones:list<array{value:string,types:list<string>,label:string,pref:bool,fax:bool}>,emails:list<array{value:string,types:list<string>,label:string,pref:bool}>}
     */
    public function communication(): array
    {
        $phones = [];
        foreach ($this->preferredFirst($this->card->select('TEL')) as $property) {
            $value = $this->telephoneValue($property);
            $key = self::phoneKey($value);
            if ($key === '') {
                continue;
            }
            $types = $this->displayTypes($property, ['work', 'home', 'cell', 'fax', 'car', 'pager', 'video', 'text']);
            $this->mergeValue($phones, $key, $value, $types, $this->isPreferred($property), $this->groupLabel($property));
        }
        $emails = [];
        foreach ($this->preferredFirst($this->card->select('EMAIL')) as $property) {
            $value = $this->clean((string) $property->getValue());
            if ($value === '') {
                continue;
            }
            $this->mergeValue($emails, mb_strtolower($value), $value, $this->displayTypes($property, ['work', 'home']), $this->isPreferred($property), $this->groupLabel($property));
        }
        $phones = array_map(static fn (array $phone): array => $phone + ['fax' => in_array('fax', $phone['types'], true) && !in_array('cell', $phone['types'], true)], array_values($phones));
        return ['phones' => $phones, 'emails' => array_values($emails)];
    }

    /** Bevorzugte Telefonnummer für Listen und Schnellaktionen (ohne reine Faxnummern). */
    public function primaryPhone(): string
    {
        foreach ($this->communication()['phones'] as $phone) {
            if (!$phone['fax']) {
                return $phone['value'];
            }
        }
        return '';
    }

    public function primaryEmail(): string
    {
        return $this->communication()['emails'][0]['value'] ?? '';
    }

    /** Vergleichsschlüssel einer Telefonnummer: Ziffern mit führendem +, 00-Präfix als +. */
    public static function phoneKey(string $value): string
    {
        $value = trim($value);
        $digits = preg_replace('/\D+/', '', $value) ?? '';
        if ($digits === '') {
            return '';
        }
        if (str_starts_with($value, '+')) {
            return '+' . $digits;
        }
        return str_starts_with($digits, '00') ? '+' . substr($digits, 2) : $digits;
    }

    /**
     * @param array<string,array<string,mixed>> $list
     * @param list<string> $types
     */
    private function mergeValue(array &$list, string $key, string $value, array $types, bool $pref, string $label): void
    {
        if (!isset($list[$key])) {
            $list[$key] = ['value' => $value, 'types' => $types, 'label' => $label, 'pref' => $pref];
            return;
        }
        $list[$key]['types'] = array_values(array_unique([...$list[$key]['types'], ...$types]));
        $list[$key]['pref'] = $list[$key]['pref'] || $pref;
        if ($list[$key]['label'] === '') {
            $list[$key]['label'] = $label;
        }
    }

    /** @param list<string> $known @return list<string> */
    private function displayTypes(Property $property, array $known): array
    {
        $types = array_map(static fn (string $type): string => in_array($type, ['mobile', 'iphone'], true) ? 'cell' : $type, $this->types($property));
        return array_values(array_intersect($known, $types));
    }

    /** Beschriftung gruppierter Eigenschaften (item1.TEL + item1.X-ABLABEL), Apple-Platzhalter bereinigt. */
    private function groupLabel(Property $property): string
    {
        $group = (string) $property->group;
        if ($group === '') {
            return '';
        }
        foreach ($this->card->select('X-ABLABEL') as $label) {
            if (strcasecmp((string) $label->group, $group) === 0) {
                return trim(preg_replace('/^_\$!<(.*)>!\$_$/', '$1', $this->clean((string) $label->getValue())) ?? '');
            }
        }
        return '';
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

    /**
     * Alle Anschriften mit stabilem Schlüssel für die Auswahl in Geschäftsvorgängen (Phase 4.3):
     * X-CALIGHT-ID, sonst ein Inhaltsschlüssel (bleibt gleich, solange die Anschrift unverändert ist).
     *
     * @return list<array{key:string,purpose:string,label:string,main:bool,extension:string,street:string,house_number:string,postal_code:string,city:string,country:string}>
     */
    public function addressList(): array
    {
        $result = [];
        foreach ($this->card->select('ADR') as $address) {
            $parts = $this->parts($address, 7);
            $id = $this->parameter($address, 'X-CALIGHT-ID');
            $main = $this->isPreferred($address);
            $result[] = [
                'key' => $id !== '' ? $id : 'adr-' . substr(hash('sha256', implode("\x1f", $parts)), 0, 16),
                'purpose' => $this->addressType($address),
                'label' => $this->parameter($address, 'X-CALIGHT-LABEL'),
                'main' => $main,
                'extension' => $parts[1],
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
        // Einheitliche Sortierung: Personen „Nachname, Vorname“ (ohne strukturierten Namen aus dem
        // Anzeigenamen abgeleitet), Organisationen nach Anzeigename. Gespeicherte Daten bleiben unverändert.
        $words = preg_split('/\s+/u', trim($display)) ?: [];
        $sort = match (true) {
            $kind === self::KIND_INDIVIDUAL && $family !== '' => trim($family . ($given !== '' ? ', ' . $given : '')),
            $kind === self::KIND_INDIVIDUAL && $organization === '' && count($words) >= 2 && !str_contains($display, ',') => array_pop($words) . ', ' . implode(' ', $words),
            default => $display,
        };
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
            'primary_email' => $this->primaryEmail(),
            'primary_phone' => $this->primaryPhone(),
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
            if ($parts[0] === $family && $parts[1] === $given && $parts[3] === $prefix) {
                return; // unverändert: Eigenschaft bleibt Byte für Byte erhalten
            }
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
            if ($parts[0] === $name) {
                return;
            }
            $parts[0] = $name;
            $existing->setParts($parts);
            return;
        }
        if ($name !== '') {
            $this->card->add('ORG', [$name]);
        }
    }

    /** Setzt die Abteilung (zweite ORG-Komponente); weitere Komponenten bleiben erhalten. */
    public function setDepartment(string $department): void
    {
        $department = $this->clean($department);
        $existing = $this->card->ORG ?? null;
        if (!$existing instanceof Property) {
            if ($department !== '') {
                $this->card->add('ORG', ['', $department]);
            }
            return;
        }
        $parts = $this->parts($existing, 1);
        if (($parts[1] ?? '') === $department) {
            return;
        }
        $parts = $this->parts($existing, 2);
        $parts[1] = $department;
        while (count($parts) > 1 && end($parts) === '') {
            array_pop($parts);
        }
        if ($parts === ['']) {
            $this->card->remove($existing);
            return;
        }
        $existing->setParts($parts);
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
     * Ersetzt alle Anschriften (bisherige Formulare und Übernahme). Hauptanschrift mit PREF und
     * Zweck $mainPurpose (Kunden: „invoice“; Lieferanten: leer, also Typ aus TYPE=work), weitere Anschriften
     * mit Zweck, Bezeichnung und stabiler ID in der übergebenen Reihenfolge.
     *
     * @param array{street:string,house_number:string,postal_code:string,city:string,country:string}|null $main
     * @param list<array{id:string,address_type:string,label:string,street:string,house_number:string,postal_code:string,city:string,country:string}> $additional
     */
    public function replaceAddresses(?array $main, array $additional, string $type, string $mainPurpose = 'invoice'): void
    {
        $this->card->remove('ADR');
        if ($main !== null && self::hasAddress($main)) {
            $property = $this->addAddress($main, $type);
            if ($this->version() === '4.0') {
                $property['PREF'] = '1';
            } else {
                $property['TYPE'] = [strtoupper($type), 'PREF'];
            }
            if ($mainPurpose !== '') {
                $property['X-CALIGHT-PURPOSE'] = $mainPurpose;
            }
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

    // ---------------------------------------------------------------------
    // Bearbeitungsmodell der Kontaktverwaltung (Phase 4.2)
    // ---------------------------------------------------------------------

    /** Von Calight bearbeitete Eigenschaften; alle übrigen bleiben im Editor unsichtbar erhalten. */
    private const EDITABLE_PROPERTIES = ['VERSION', 'PRODID', 'UID', 'KIND', 'X-ADDRESSBOOKSERVER-KIND', 'FN', 'N', 'ORG', 'TITLE', 'NOTE',
        'EMAIL', 'TEL', 'ADR', 'URL', 'CATEGORIES', 'PHOTO', 'REV'];
    /**
     * Telefontypen als Kombination aus Bereich (WORK/HOME) und Art (CELL/FAX), z. B. TYPE=WORK,CELL.
     * Unbekannte Werte (VOICE, IPHONE, X-…) bleiben beim Speichern erhalten; geschrieben wird nur bei Typwechsel.
     */
    public const PHONE_TYPES = ['work', 'work_cell', 'home', 'home_cell', 'cell', 'work_fax', 'home_fax', 'fax', 'other'];
    private const PHONE_TYPE_TOKENS = ['work', 'home', 'cell', 'mobile', 'iphone', 'fax'];
    /** Einheitliche Bezeichnungen (Editor, Detailseite, Auswahl). */
    public const TYPE_LABELS = [
        'work' => 'Geschäftlich', 'work_cell' => 'Geschäftlich mobil', 'home' => 'Privat', 'home_cell' => 'Privat mobil',
        'cell' => 'Mobil', 'work_fax' => 'Fax geschäftlich', 'home_fax' => 'Fax privat', 'fax' => 'Fax', 'other' => 'Sonstige',
    ];
    public const EMAIL_TYPES = ['work', 'home', 'other'];

    /**
     * Editorsicht: Mehrfachwerte tragen eine Referenz „NAME:Index“ auf die Eigenschaft der aktuellen
     * Fassung. Die Referenzen gelten nur zusammen mit der Kontaktversion (optimistische Sperre).
     *
     * @return array<string,mixed>
     */
    public function editable(): array
    {
        [$prefix, $given, $family] = $this->personName();
        // „Bevorzugt“ markiert genau den Hauptwert je Liste (bei fremden vCards können mehrere Werte
        // PREF tragen); Speichern ohne Änderung der Auswahl lässt die Kennzeichnungen unverändert.
        $primaryEmail = $this->primaryOf(array_values($this->card->select('EMAIL')), true);
        $primaryPhone = $this->primaryOf(array_values($this->card->select('TEL')), true);
        $primaryAddress = $this->primaryOf(array_values($this->card->select('ADR')), false);
        $emails = [];
        foreach (array_values($this->card->select('EMAIL')) as $index => $property) {
            $emails[] = ['ref' => 'EMAIL:' . $index, 'value' => $this->clean((string) $property->getValue()),
                'type' => $this->knownType($property, self::EMAIL_TYPES), 'pref' => $property === $primaryEmail];
        }
        $phones = [];
        foreach (array_values($this->card->select('TEL')) as $index => $property) {
            $phones[] = ['ref' => 'TEL:' . $index, 'value' => $this->telephoneValue($property),
                'type' => $this->knownType($property, self::PHONE_TYPES), 'pref' => $property === $primaryPhone];
        }
        $addresses = [];
        foreach (array_values($this->card->select('ADR')) as $index => $property) {
            $main = $property === $primaryAddress;
            $addresses[] = ['ref' => 'ADR:' . $index, 'purpose' => $this->addressType($property),
                'label' => $this->parameter($property, 'X-CALIGHT-LABEL'), 'main' => $main,
                'extension' => $this->parts($property, 7)[1]] + $this->addressValues($property);
        }
        $websites = [];
        foreach (array_values($this->card->select('URL')) as $index => $property) {
            $websites[] = ['ref' => 'URL:' . $index, 'value' => $this->clean((string) $property->getValue())];
        }
        return [
            'kind' => $this->kind(), 'formatted_name' => $this->formattedName(), 'prefix' => $prefix, 'given_name' => $given,
            'family_name' => $family, 'organization' => $this->organization(), 'department' => $this->department(), 'title' => $this->title(), 'note' => $this->note(),
            'categories' => $this->categories(), 'emails' => $emails, 'phones' => $phones, 'addresses' => $addresses,
            'websites' => $websites, 'has_photo' => $this->card->select('PHOTO') !== [], 'other_properties' => $this->otherProperties(),
        ];
    }

    /**
     * Übernimmt die Editorangaben gezielt: bekannte Werte werden in place geändert (Parameter,
     * Gruppen und unbekannte TYPE-Werte bleiben), entfernte Referenzen gelöscht, neue ergänzt.
     *
     * @param array<string,mixed> $data
     */
    public function applyEditable(array $data): void
    {
        $kind = (string) ($data['kind'] ?? $this->kind());
        if ($kind !== $this->kind()) {
            $this->setKind($kind); // nur bei Wechsel, sonst bleibt KIND an seiner Stelle
        }
        $this->setPersonName((string) ($data['prefix'] ?? ''), (string) ($data['given_name'] ?? ''), (string) ($data['family_name'] ?? ''));
        $this->setOrganization((string) ($data['organization'] ?? ''));
        if (array_key_exists('department', $data)) {
            $this->setDepartment((string) $data['department']);
        }
        $this->setTitle((string) ($data['title'] ?? ''));
        $this->setNote((string) ($data['note'] ?? ''));
        $formatted = $this->clean((string) ($data['formatted_name'] ?? ''));
        if ($formatted === '') {
            $name = trim($this->clean((string) ($data['given_name'] ?? '')) . ' ' . $this->clean((string) ($data['family_name'] ?? '')));
            $organization = $this->clean((string) ($data['organization'] ?? ''));
            $formatted = $kind === self::KIND_ORG ? ($organization !== '' ? $organization : $name) : ($name !== '' ? $name : $organization);
        }
        if ($formatted === '') {
            throw new ContactValidationException([$kind === self::KIND_ORG ? 'Der Name der Organisation ist erforderlich.' : 'Vor- oder Nachname ist erforderlich.']);
        }
        $this->setFormattedName($formatted);

        $this->applyList('EMAIL', $this->listInput($data['emails'] ?? []), function (Property $property, array $row): void {
            $value = $this->clean((string) $row['value']);
            if ($this->clean((string) $property->getValue()) !== $value) {
                $property->setValue($value);
            }
            $this->setKnownType($property, self::EMAIL_TYPES, (string) ($row['type'] ?? 'other'));
        }, function (array $row): array {
            $value = $this->clean((string) $row['value']);
            if ($value !== '' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                throw new ContactValidationException(['Ungültige E-Mail-Adresse: ' . $value]);
            }
            return [$value, []];
        }, true);
        $this->applyList('TEL', $this->listInput($data['phones'] ?? []), function (Property $property, array $row): void {
            $value = $this->clean((string) $row['value']);
            $uri = isset($property['VALUE']) && strtolower((string) $property['VALUE']) === 'uri';
            if ($this->telephoneValue($property) !== $value) {
                $property->setValue($uri ? 'tel:' . $value : $value);
            }
            $this->setKnownType($property, self::PHONE_TYPES, (string) ($row['type'] ?? 'other'));
        }, fn (array $row): array => [$this->clean((string) $row['value']), []], true);
        $this->applyList('URL', $this->listInput($data['websites'] ?? []), function (Property $property, array $row): void {
            $value = $this->clean((string) $row['value']);
            if ($this->clean((string) $property->getValue()) !== $value) {
                $property->setValue($value);
            }
        }, fn (array $row): array => [$this->clean((string) $row['value']), []], false);
        $this->applyAddresses($this->listInput($data['addresses'] ?? [], true));
        $this->setCategories(is_array($data['categories'] ?? null) ? array_map('strval', $data['categories']) : []);
    }

    /** @param list<string> $categories */
    public function setCategories(array $categories): void
    {
        $clean = [];
        foreach ($categories as $category) {
            $category = $this->clean(str_replace(',', ' ', $category));
            if ($category !== '' && !in_array(mb_strtolower($category), array_map('mb_strtolower', $clean), true)) {
                $clean[] = $category;
            }
        }
        if ($clean === $this->categories()) {
            return;
        }
        $this->card->remove('CATEGORIES');
        if ($clean !== []) {
            $this->card->add('CATEGORIES', $clean);
        }
    }

    /**
     * Namen unbekannter, erhaltener Eigenschaften (Hinweis „Weitere Angaben“ im Editor).
     *
     * @return list<string>
     */
    public function otherProperties(): array
    {
        $names = [];
        foreach ($this->card->children() as $child) {
            if ($child instanceof Property && !in_array(strtoupper($child->name), self::EDITABLE_PROPERTIES, true)) {
                $names[strtoupper($child->name)] = true;
            }
        }
        return array_keys($names);
    }

    /**
     * Eingebettetes Foto als Rohdaten (vCard 4.0 data:-URI, vCard 3.0 ENCODING=b). Fotos als
     * externe URL liefern null; sie werden nie abgerufen.
     */
    public function photoData(): ?string
    {
        $photo = $this->card->select('PHOTO')[0] ?? null;
        if (!$photo instanceof Property) {
            return null;
        }
        $value = (string) $photo->getValue();
        if (str_starts_with(strtolower($value), 'data:')) {
            $comma = strpos($value, ',');
            if ($comma === false) {
                return null;
            }
            $meta = strtolower(substr($value, 5, $comma - 5));
            $payload = substr($value, $comma + 1);
            $decoded = str_contains($meta, ';base64') ? base64_decode($payload, true) : rawurldecode($payload);
            return is_string($decoded) && $decoded !== '' ? $decoded : null;
        }
        if ($photo instanceof Property\Binary) {
            return $value !== '' ? $value : null;
        }
        return null;
    }

    /** Ersetzt das Foto durch ein JPEG (bereits verkleinert und geprüft). */
    public function setPhoto(string $jpeg): void
    {
        $this->card->remove('PHOTO');
        if ($this->version() === '4.0') {
            $this->card->add('PHOTO', 'data:image/jpeg;base64,' . base64_encode($jpeg));
            return;
        }
        $this->card->add('PHOTO', $jpeg, ['ENCODING' => 'b', 'TYPE' => 'JPEG']);
    }

    public function removePhoto(): void
    {
        $this->card->remove('PHOTO');
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function listInput(mixed $rows, bool $addresses = false): array
    {
        if (!is_array($rows)) {
            throw new ContactValidationException(['Ungültige Listenangabe.']);
        }
        $result = [];
        foreach (array_values($rows) as $row) {
            if (!is_array($row)) {
                throw new ContactValidationException(['Ungültige Listenangabe.']);
            }
            if (!$addresses && $this->clean((string) ($row['value'] ?? '')) === '') {
                continue;
            }
            if ($addresses && !self::hasAddress(array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $row))) {
                continue;
            }
            $result[] = $row;
        }
        return $result;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param callable(Property,array<string,mixed>):void $update
     * @param callable(array<string,mixed>):array{0:string,1:array<string,mixed>} $create
     */
    private function applyList(string $name, array $rows, callable $update, callable $create, bool $preferable): void
    {
        $existing = array_values($this->card->select($name));
        $kept = [];
        $targets = [];
        foreach ($rows as $row) {
            $ref = (string) ($row['ref'] ?? '');
            $property = null;
            if ($ref !== '') {
                [$refName, $index] = array_pad(explode(':', $ref, 2), 2, '');
                $property = strtoupper($refName) === $name && ctype_digit($index) ? ($existing[(int) $index] ?? null) : null;
                if ($property === null || isset($kept[(int) $index])) {
                    throw new ContactConflictException('Der Kontakt wurde zwischenzeitlich geändert. Bitte neu laden.');
                }
                $kept[(int) $index] = true;
                $create($row); // gleiche Prüfung wie bei neuen Werten
                $update($property, $row);
                $isNew = false;
            } else {
                [$value, $parameters] = $create($row);
                $property = $this->card->add($name, $value, $parameters);
                if ($name === 'EMAIL' || $name === 'TEL') {
                    $update($property, $row);
                }
                $isNew = true;
            }
            $targets[] = [$property, (bool) ($row['pref'] ?? false), $isNew];
        }
        foreach ($existing as $index => $property) {
            if (!isset($kept[$index])) {
                $this->removeGrouped($property);
            }
        }
        if ($preferable) {
            $this->setPreferred($targets);
        }
    }

    /**
     * Entfernt einen Wert samt Begleiteigenschaften derselben Gruppe (z. B. Apple `item1.X-ABLabel`),
     * damit gelöschte Werte keine verwaisten Bezeichnungen hinterlassen. Andere Gruppen bleiben.
     */
    private function removeGrouped(Property $property): void
    {
        $group = (string) ($property->group ?? '');
        $this->card->remove($property);
        if ($group === '') {
            return;
        }
        foreach ($this->card->children() as $child) {
            if ($child instanceof Property && strcasecmp((string) ($child->group ?? ''), $group) === 0) {
                $this->card->remove($child);
            }
        }
    }

    /** @param list<array<string,mixed>> $rows */
    private function applyAddresses(array $rows): void
    {
        $existing = array_values($this->card->select('ADR'));
        $kept = [];
        $targets = [];
        $mainSeen = false;
        foreach ($rows as $row) {
            $values = [];
            foreach (['street', 'house_number', 'postal_code', 'city', 'country'] as $key) {
                $values[$key] = $this->clean((string) ($row[$key] ?? ''));
            }
            $ref = (string) ($row['ref'] ?? '');
            if ($ref !== '') {
                [$refName, $index] = array_pad(explode(':', $ref, 2), 2, '');
                $property = strtoupper($refName) === 'ADR' && ctype_digit($index) ? ($existing[(int) $index] ?? null) : null;
                if ($property === null || isset($kept[(int) $index])) {
                    throw new ContactConflictException('Der Kontakt wurde zwischenzeitlich geändert. Bitte neu laden.');
                }
                $kept[(int) $index] = true;
                $parts = $this->parts($property, 7);
                $street = trim($values['street'] . ($values['house_number'] !== '' ? ' ' . $values['house_number'] : ''));
                if ($this->addressValues($property) !== $values) {
                    $parts[2] = $street;
                    $parts[3] = $values['city'];
                    $parts[5] = $values['postal_code'];
                    $parts[6] = $values['country'];
                    $property->setParts($parts);
                    unset($property['X-CALIGHT-HOUSE-NUMBER']);
                    if ($values['house_number'] !== '') {
                        $property['X-CALIGHT-HOUSE-NUMBER'] = $values['house_number'];
                    }
                }
                $isNew = false;
            } else {
                $property = $this->addAddress($values, '');
                $property['X-CALIGHT-ID'] = \App\Support\Uuid::v4();
                $isNew = true;
            }
            // Adresszusatz (ADR-Komponente „extended address“), z. B. c/o oder Gebäudeteil.
            // Fehlt das Feld (ältere Aufrufer), bleibt ein vorhandener Zusatz unverändert.
            $extension = $this->clean((string) ($row['extension'] ?? ''));
            $parts = $this->parts($property, 7);
            if (array_key_exists('extension', $row) && $parts[1] !== $extension) {
                $parts[1] = $extension;
                $property->setParts($parts);
            }
            // Adresstyp und Bezeichnung nur bei Änderung schreiben: Unveränderte Anschriften fremder
            // vCards bleiben unverändert (TYPE, Gruppen, Labels, PREF).
            $this->setAddressType($property, (string) ($row['purpose'] ?? ''), $isNew);
            $label = $this->clean((string) ($row['label'] ?? ''));
            if ($label !== $this->parameter($property, 'X-CALIGHT-LABEL')) {
                unset($property['X-CALIGHT-LABEL']);
                if ($label !== '') {
                    $property['X-CALIGHT-LABEL'] = $label;
                }
            }
            $main = !$mainSeen && (bool) ($row['main'] ?? false);
            $mainSeen = $mainSeen || $main;
            $targets[] = [$property, $main, $isNew];
        }
        $hadMain = false;
        foreach ($existing as $index => $property) {
            $hadMain = $hadMain || $this->isPreferred($property);
            if (!isset($kept[$index])) {
                $this->removeGrouped($property);
            }
        }
        // Eine Hauptanschrift wird nur festgelegt, wenn es vorher eine gab oder Anschriften neu sind.
        if (!$mainSeen && $targets !== [] && ($hadMain || array_filter($targets, static fn (array $target): bool => $target[2]) !== [])) {
            $targets[0][1] = true;
        }
        $this->setPreferred($targets, false);
    }

    /**
     * Genau ein Wert einer Liste ist bevorzugt (PREF=1 bzw. TYPE=PREF), sofern einer gewählt wurde.
     *
     * Unverändert bleibt die Liste, wenn die Auswahl dem bisherigen Stand entspricht – auch bei
     * fremden vCards mit mehreren bevorzugten Werten (PREF=1 und PREF=2, doppelte Einträge). Ein
     * einzelner vorhandener Wert ohne Kennzeichnung bleibt ohne (die Oberfläche markiert einen
     * einzelnen Eintrag nur zur Anzeige als bevorzugt).
     *
     * @param list<array{0:Property,1:bool,2?:bool}> $targets [Eigenschaft, bevorzugt, neu]
     * @param bool $ranked Hauptwert nach PREF-Rang (Telefon, E-Mail) statt nach Reihenfolge (Anschriften)
     */
    private function setPreferred(array $targets, bool $ranked = true): void
    {
        $existing = [];
        $wanted = null;
        $wantedNew = false;
        foreach ($targets as $target) {
            if (!($target[2] ?? false)) {
                $existing[] = $target[0];
            }
            if ($wanted === null && $target[1]) {
                $wanted = $target[0];
                $wantedNew = $target[2] ?? false;
            }
        }
        $current = $this->primaryOf($existing, $ranked);
        if (!$wantedNew && ($wanted === $current || ($current === null && count($targets) === 1))) {
            return; // Auswahl entspricht dem bisherigen Hauptwert: nichts ändern
        }
        $chosen = false;
        foreach ($targets as [$property, $preferred]) {
            $preferred = $preferred && !$chosen;
            $chosen = $chosen || $preferred;
            if ($preferred === $this->isPreferred($property)) {
                continue;
            }
            unset($property['PREF']);
            $types = array_values(array_filter($this->rawTypes($property), static fn (string $t): bool => strtolower($t) !== 'pref'));
            if ($preferred) {
                if ($this->version() === '4.0') {
                    $property['PREF'] = '1';
                } else {
                    $types[] = 'PREF';
                }
            }
            $this->writeTypes($property, $types);
        }
    }

    /**
     * Hauptwert einer Liste: der bevorzugte Wert mit dem höchsten Rang (PREF=1 vor PREF=2, sonst
     * Reihenfolge) bzw. bei Anschriften der erste bevorzugte. Grundlage für die Auswahl im Editor.
     *
     * @param list<Property> $properties
     */
    private function primaryOf(array $properties, bool $ranked): ?Property
    {
        $preferred = array_values(array_filter($properties, fn (Property $property): bool => $this->isPreferred($property)));
        if ($preferred === []) {
            return null;
        }
        return $ranked ? $this->preferredFirst($preferred)[0] : $preferred[0];
    }

    /**
     * Adresstyp einer Anschrift: ausdrücklicher Calight-Parameter (auch ältere Werte), sonst TYPE
     * (billing/delivery nach RFC 9554, work, home), sonst „other“. Die Hauptanschrift (PREF) ist
     * davon unabhängig; eine geschäftliche Anschrift gilt nie automatisch als Rechnungsadresse.
     */
    public function addressType(Property $address): string
    {
        $purpose = strtolower($this->parameter($address, 'X-CALIGHT-PURPOSE'));
        if ($purpose === 'invoice' || $purpose === 'billing') {
            return 'billing';
        }
        if (in_array($purpose, ['delivery', 'site', 'other', 'work', 'home'], true)) {
            return $purpose;
        }
        $types = $this->types($address);
        foreach (['billing', 'delivery', 'work', 'home'] as $type) {
            if (in_array($type, $types, true)) {
                return $type;
            }
        }
        return 'other';
    }

    /**
     * Setzt den Adresstyp minimal: nur die Typwerte work/home/billing/delivery werden ersetzt,
     * unbekannte TYPE-Werte (z. B. postal, PREF in vCard 3.0) bleiben. billing/delivery stehen in
     * vCard 4.0 im Standard-TYPE, in vCard 3.0 nur im Calight-Parameter. „Baustelle“ (site) bietet
     * der Editor nur für bestehende Baustellenanschriften an; gespeichert wird sie als Calight-Parameter.
     */
    private function setAddressType(Property $property, string $type, bool $isNew): void
    {
        $current = $isNew ? null : $this->addressType($property);
        $type = $type === 'invoice' ? 'billing' : $type; // älterer Wert der Programmierschnittstelle
        if (!in_array($type, [...self::ADDRESS_TYPES, 'site'], true)) {
            $type = 'other';
        }
        if ($current === $type) {
            return;
        }
        $v4 = $this->version() === '4.0';
        $types = array_values(array_filter($this->rawTypes($property), static fn (string $t): bool => !in_array(strtolower($t), self::ADDRESS_TYPE_TOKENS, true)));
        if (in_array($type, ['work', 'home'], true) || ($v4 && in_array($type, ['billing', 'delivery'], true))) {
            $types[] = $v4 ? $type : strtoupper($type);
        }
        $this->writeTypes($property, $types);
        unset($property['X-CALIGHT-PURPOSE']);
        if ($type === 'site' || (!$v4 && in_array($type, ['billing', 'delivery'], true))) {
            $property['X-CALIGHT-PURPOSE'] = $type;
        }
    }

    /** @param list<string> $known */
    private function knownType(Property $property, array $known): string
    {
        $types = $this->types($property);
        if ($known === self::PHONE_TYPES) {
            return self::phoneType($types);
        }
        foreach ($known as $type) {
            if ($type !== 'other' && in_array($type, $types, true)) {
                return $type;
            }
        }
        if (in_array('mobile', $types, true) && in_array('cell', $known, true)) {
            return 'cell';
        }
        return 'other';
    }

    /**
     * Ersetzt den Calight-Typ, unbekannte TYPE-Werte (z. B. voice, internet) bleiben.
     *
     * @param list<string> $known
     */
    private function setKnownType(Property $property, array $known, string $type): void
    {
        $type = in_array($type, $known, true) ? $type : 'other';
        if ($this->knownType($property, $known) === $type) {
            return;
        }
        $tokens = $known === self::PHONE_TYPES ? self::PHONE_TYPE_TOKENS : [...$known, 'mobile'];
        $types = array_values(array_filter($this->rawTypes($property), static fn (string $t): bool => !in_array(strtolower($t), $tokens, true)));
        foreach ($type === 'other' ? [] : explode('_', $type) as $token) {
            $types[] = $this->version() === '4.0' ? $token : strtoupper($token);
        }
        $this->writeTypes($property, $types);
    }

    /**
     * Calight-Telefontyp aus TYPE-Werten: CELL/MOBILE/IPHONE (iOS) = mobil, FAX = Fax, jeweils mit WORK/HOME.
     *
     * @param list<string> $types kleingeschrieben
     */
    public static function phoneType(array $types): string
    {
        $area = in_array('work', $types, true) ? 'work' : (in_array('home', $types, true) ? 'home' : '');
        $kind = array_intersect(['cell', 'mobile', 'iphone'], $types) !== [] ? 'cell' : (in_array('fax', $types, true) ? 'fax' : '');
        if ($kind === '') {
            return $area !== '' ? $area : 'other';
        }
        return $area !== '' ? $area . '_' . $kind : $kind;
    }

    /** @return list<string> TYPE-Werte in Originalschreibweise */
    private function rawTypes(Property $property): array
    {
        $type = $property['TYPE'] ?? null;
        if ($type === null) {
            return [];
        }
        $values = [];
        foreach ($type->getParts() as $part) {
            foreach (explode(',', (string) $part) as $value) {
                if (trim($value) !== '') {
                    $values[] = trim($value);
                }
            }
        }
        return $values;
    }

    /** @param list<string> $types */
    private function writeTypes(Property $property, array $types): void
    {
        unset($property['TYPE']);
        if ($types !== []) {
            $property['TYPE'] = count($types) === 1 ? $types[0] : $types;
        }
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
        if ($type !== '') {
            $property['TYPE'] = $this->version() === '4.0' ? strtolower($type) : strtoupper($type);
        }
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
            // Gleiche Einordnung wie phoneType(): CELL/MOBILE/IPHONE = mobil, reine Faxnummern nie als Telefon.
            $kind = self::phoneType($types);
            if (in_array($kind, ['fax', 'work_fax', 'home_fax'], true)) {
                continue;
            }
            if (in_array($kind, ['cell', 'work_cell', 'home_cell'], true) === $mobile) {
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
            $current = match ($name) {
                'NOTE' => trim(str_replace("\r", '', (string) $existing->getValue())),
                'TEL' => $this->telephoneValue($existing),
                default => $this->clean((string) $existing->getValue()),
            };
            if ($current !== $value) {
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
        $first = $existing[0] ?? null;
        if ($first instanceof Property && $this->clean((string) $first->getValue()) === $value) {
            return; // unverändert (auch weitere Fassungen bleiben erhalten)
        }
        array_shift($existing);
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
