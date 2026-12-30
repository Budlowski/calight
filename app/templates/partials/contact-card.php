<?php
/**
 * Kontaktkarte (Objekt, Auftrag): Bild bzw. Initialen, Name (verlinkt bei Leserecht), Organisation,
 * Kennzeichen, Telefon/E-Mail mit Kopierknopf und Notizen. Gegenstück in JS: Calight.contactCard
 * (gleiches Markup). Liefert eine Funktion, die ein <li class="object-person"> erzeugt.
 *
 * Felder von $person: contactId, name, organization?, canOpen?, hasPhoto?, primary?,
 * badges? (list<array{0:string,1:string}> Text, CSS-Klasse), phones? (list<string>), email?, notes? (list<string>)
 */
declare(strict_types=1);

return static function (array $person, callable $escape): string {
    $tel = static fn (string $phone): string => 'tel:' . preg_replace('/[^0-9+]/', '', $phone);
    $copy = static fn (string $value, string $label): string => '<button class="icon-button contact-copy" type="button" data-icon="copy" data-copy="'
        . $escape($value) . '" title="' . $escape($label) . ' kopieren" aria-label="' . $escape($label) . ' kopieren"></button>';
    $id = (string) ($person['contactId'] ?? '');
    $name = (string) ($person['name'] ?? '');
    $canOpen = ($person['canOpen'] ?? false) && $id !== '';
    $html = '<li class="object-person' . (($person['primary'] ?? false) ? ' is-primary' : '') . '">';
    $html .= $canOpen && ($person['hasPhoto'] ?? false)
        ? '<img class="contact-avatar" src="/api/contacts/' . $escape(rawurlencode($id)) . '/photo" alt="" loading="lazy" width="36" height="36">'
        : '<span class="contact-avatar" aria-hidden="true">' . $escape(\App\Domain\Contact\VCardDocument::initials($name)) . '</span>';
    $html .= '<div class="object-person-body"><div class="object-person-name"><strong>'
        . ($canOpen ? '<a href="/contacts/' . $escape(rawurlencode($id)) . '">' . $escape($name) . '</a>' : $escape($name)) . '</strong>';
    if (($person['organization'] ?? '') !== '') $html .= '<span class="muted">' . $escape((string) $person['organization']) . '</span>';
    $html .= '</div>';
    $badges = $person['badges'] ?? [];
    if ($badges !== []) {
        $html .= '<div class="object-person-roles">';
        foreach ($badges as [$text, $class]) $html .= '<span class="status-badge ' . $escape($class) . '">' . $escape($text) . '</span>';
        $html .= '</div>';
    }
    $phones = array_values(array_unique(array_filter(array_map('strval', $person['phones'] ?? []))));
    $email = (string) ($person['email'] ?? '');
    if ($phones !== [] || $email !== '') {
        $html .= '<ul class="object-person-communication">';
        foreach ($phones as $phone) $html .= '<li><a href="' . $escape($tel($phone)) . '" data-icon="phone">' . $escape($phone) . '</a>' . $copy($phone, 'Telefonnummer') . '</li>';
        if ($email !== '') $html .= '<li><a href="mailto:' . $escape($email) . '" data-icon="mail" title="' . $escape($email) . '">' . $escape($email) . '</a>' . $copy($email, 'E-Mail-Adresse') . '</li>';
        $html .= '</ul>';
    }
    foreach (array_unique($person['notes'] ?? []) as $note) $html .= '<p class="muted object-contact-note">' . $escape((string) $note) . '</p>';
    return $html . '</div></li>';
};
