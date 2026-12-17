<?php

declare(strict_types=1);

namespace App\Infrastructure\WebDav;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Sichere Auswertung von WebDAV-Multistatus-Antworten (RFC 4918): ohne DTD/Entitäten (XXE),
 * ohne Netzwerkzugriff des Parsers, nur Elemente aus erfolgreichen propstat-Blöcken.
 */
final class MultiStatus
{
    public const DAV = 'DAV:';

    /**
     * @return list<array{href:string,props:array<string,DOMElement>}> Eigenschaften als "{ns}name"
     */
    public static function parse(string $xml): array
    {
        if (trim($xml) === '') {
            throw new WebDavException('xml', 'Der Server hat eine leere Antwort geliefert.');
        }
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml) === 1) {
            throw new WebDavException('xml', 'Die Serverantwort enthält unzulässige XML-Deklarationen.');
        }
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$loaded || $document->documentElement === null) {
            throw new WebDavException('xml', 'Die Serverantwort ist kein gültiges WebDAV-XML.');
        }
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('d', self::DAV);
        $result = [];
        foreach ($xpath->query('/d:multistatus/d:response') ?: [] as $response) {
            $href = trim((string) $xpath->evaluate('string(d:href)', $response));
            $props = [];
            foreach ($xpath->query('d:propstat', $response) ?: [] as $propstat) {
                $status = (string) $xpath->evaluate('string(d:status)', $propstat);
                if (preg_match('# 2\d\d #', $status . ' ') !== 1) {
                    continue;
                }
                foreach ($xpath->query('d:prop/*', $propstat) ?: [] as $prop) {
                    if ($prop instanceof DOMElement) {
                        $props['{' . $prop->namespaceURI . '}' . $prop->localName] = $prop;
                    }
                }
            }
            $result[] = ['href' => $href, 'props' => $props];
        }
        if ($result === [] && $document->documentElement->localName !== 'multistatus') {
            throw new WebDavException('not_dav', 'Der Server hat keine WebDAV-Antwort geliefert. Ist die Adresse ein CardDAV-Server?');
        }
        return $result;
    }

    /** Erstes href innerhalb einer Eigenschaft (z. B. current-user-principal). */
    public static function href(?DOMElement $property): string
    {
        if ($property === null) {
            return '';
        }
        foreach ($property->getElementsByTagNameNS(self::DAV, 'href') as $href) {
            return trim($href->textContent);
        }
        return '';
    }

    /** Namen der Kindelemente als "{ns}name" (resourcetype, privilege-set). @return list<string> */
    public static function childNames(?DOMElement $property): array
    {
        $names = [];
        if ($property === null) {
            return $names;
        }
        foreach ($property->getElementsByTagName('*') as $child) {
            $names[] = '{' . $child->namespaceURI . '}' . $child->localName;
        }
        return $names;
    }
}
