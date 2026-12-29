<?php

declare(strict_types=1);

namespace App\Application;

use App\Infrastructure\Pdf\PdfFont;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use InvalidArgumentException;

final readonly class DocumentSettingsService
{
    /**
     * Frühere Seitenlayout-Einstellungen, die seit den gemeinsamen PDF-Vorlagen (5.7.1) wirkungslos sind:
     * Ränder, Logorahmen und -position sowie Anschriftenmodus legt die Vorlage fest (die Geometrie der
     * klassischen Vorlage ist normativ). Sie werden beim nächsten Speichern entfernt.
     */
    public const OBSOLETE = ['activeTemplate','logoPosition','logoWidth','logoHeight','marginLeft','marginRight','marginTop','marginBottom','addressMode'];

    /** Rechnungsbedingungen der eigenen Rechnungserstellung (Phase 5.7.3); ohne Migration in den Dokumenteinstellungen. */
    public const INVOICE_DEFAULTS = ['invoiceIntroText'=>'','invoiceClosingText'=>'','invoicePaymentDays'=>14,'invoicePaymentTerms'=>'','invoiceNotes'=>'','invoiceShowLongTexts'=>true];

    /** Bundesland für gesetzliche Feiertage (leer = nur bundesweite Feiertage). */
    public const COMPANY_DEFAULTS = ['federalState'=>''];

    public function __construct(private DocumentSettingsRepository $repository) {}
    /** @return array<string,mixed> */
    public function get(): array { return $this->repository->get()+self::INVOICE_DEFAULTS+self::COMPANY_DEFAULTS; }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function save(array $input): array
    {
        $current=$this->get();
        $booleans=['showEmptyTitles','showHeader','showFooter','showProjectInfo','showTitleSummary','invoiceShowLongTexts'];
        foreach(self::OBSOLETE as $key)unset($current[$key]);
        foreach(array_keys($current) as $key){
            if(in_array($key,['logoData','pdfTemplates','pdfFont','baseFontSize'],true)||!array_key_exists($key,$input))continue;
            $current[$key]=in_array($key,$booleans,true)?filter_var($input[$key],FILTER_VALIDATE_BOOLEAN):trim((string)$input[$key]);
        }
        if(!preg_match('/^#[0-9a-fA-F]{6}$/',(string)$current['accentColor']))throw new InvalidArgumentException('Die Akzentfarbe muss als Hex-Farbe angegeben werden.');
        if(!preg_match('/^(0|[1-9][0-9]?)([.,][0-9]{1,2})?$/',(string)($current['vatRate']??'')))throw new InvalidArgumentException('Der Umsatzsteuersatz ist ungültig.');
        if($current['federalState']!==''&&PublicHolidays::state($current['federalState'])===null)throw new InvalidArgumentException('Das Bundesland ist ungültig.');
        $current['vatRate']=str_replace(',','.',(string)$current['vatRate']);
        if(!in_array($current['taxMode']??'standard',['standard','exempt'],true))throw new InvalidArgumentException('Die steuerliche Behandlung ist ungültig.');
        if(!in_array($current['validityMode']??'duration',['duration','date'],true))throw new InvalidArgumentException('Die Art der Angebotsgültigkeit ist ungültig.');
        $fileNamePattern=(string)($current['fileNamePattern']??'');
        if($fileNamePattern===''||mb_strlen($fileNamePattern)>150||preg_match('/[\\\\\/<>:"|?*]/u',$fileNamePattern))throw new InvalidArgumentException('Die Dateinamenvorlage ist ungültig.');
        $withoutPlaceholders=preg_replace('/\{(?:JJJJ|MM|TT|DOKUMENTTYP|DOKUMENTNUMMER)\}/','',$fileNamePattern);
        if($withoutPlaceholders===null||str_contains($withoutPlaceholders,'{')||str_contains($withoutPlaceholders,'}'))throw new InvalidArgumentException('Die Dateinamenvorlage enthält einen unbekannten Platzhalter.');
        if(($current['validityMode']??'duration')==='date'&&!preg_match('/^\d{4}-\d{2}-\d{2}$/',(string)($current['validityDate']??'')))throw new InvalidArgumentException('Das Gültigkeitsdatum ist ungültig.');
        $days=filter_var($current['validityDays']??null,FILTER_VALIDATE_INT);
        if($days===false||$days<1||$days>3650)throw new InvalidArgumentException('Die Gültigkeitsdauer muss zwischen 1 und 3650 Tagen liegen.');
        $current['validityDays']=$days;
        $paymentDays=filter_var($current['invoicePaymentDays']??null,FILTER_VALIDATE_INT);
        if($paymentDays===false||$paymentDays<0||$paymentDays>365)throw new InvalidArgumentException('Das Zahlungsziel für Rechnungen muss zwischen 0 und 365 Tagen liegen.');
        $current['invoicePaymentDays']=$paymentDays;
        foreach(['invoiceIntroText','invoiceClosingText','invoicePaymentTerms','invoiceNotes'] as $key){
            if(mb_strlen((string)$current[$key])>4000)throw new InvalidArgumentException('Die Rechnungstexte dürfen höchstens 4000 Zeichen lang sein.');
        }
        // Grundschrift der PDF-Vorlagen: 9 bis 10,5 pt. Frühere kleinere Werte werden auf 9 pt angehoben.
        if(($input['baseFontSize']??null)==='')unset($input['baseFontSize']);
        if(array_key_exists('baseFontSize',$input)){
            $size=filter_var($input['baseFontSize'],FILTER_VALIDATE_FLOAT);
            if($size===false||$size<LetterheadPdf::BASE_FONT_MIN||$size>LetterheadPdf::BASE_FONT_MAX)throw new InvalidArgumentException('Die Schriftgröße ist ungültig.');
        }
        $current['baseFontSize']=LetterheadPdf::baseFontSize($input['baseFontSize']??$current['baseFontSize']??null);
        $font=static fn(mixed $value):?string=>is_string($value)&&isset(PdfFont::OPTIONS[$value])?$value:null;
        if(array_key_exists('pdfFont',$input)&&$font($input['pdfFont'])===null)throw new InvalidArgumentException('Die Schriftart ist ungültig.');
        $current['pdfFont']=$font($input['pdfFont']??null)??$font($current['pdfFont']??null)??PdfFont::NOTO_SANS;
        if(array_key_exists('logoData',$input))$current['logoData']=$this->validateLogo($input['logoData']);
        // PDF-Standardvorlage je Dokumentart (Phase 5.7.1); fehlende Angaben behalten ihren bisherigen Wert.
        if(array_key_exists('pdfTemplates',$input))$current['pdfTemplates']=PdfTemplates::validate($input['pdfTemplates'])+(is_array($current['pdfTemplates']??null)?$current['pdfTemplates']:[]);
        $this->repository->save($current);return $current;
    }

    private function validateLogo(mixed $value): ?string
    {
        if($value===null||$value==='')return null;
        if(!is_string($value)||strlen($value)>1_500_000||!preg_match('#^data:image/(png|jpeg);base64,([A-Za-z0-9+/=]+)$#',$value,$match))throw new InvalidArgumentException('Das Logo muss eine PNG- oder JPEG-Datei mit höchstens 1 MB sein.');
        $binary=base64_decode($match[2],true);if($binary===false||strlen($binary)>1_000_000)throw new InvalidArgumentException('Das Logo ist ungültig oder zu groß.');
        $png=str_starts_with($binary,"\x89PNG\r\n\x1a\n");$jpg=str_starts_with($binary,"\xff\xd8\xff");
        if(!$png&&!$jpg)throw new InvalidArgumentException('Der Inhalt des Logos entspricht nicht dem angegebenen Bildformat.');
        return $value;
    }
}
