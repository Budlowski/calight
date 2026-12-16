<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Contact\ContactValidationException;
use App\Domain\Contact\VCardDocument;
use App\Infrastructure\Persistence\AttachmentStore;
use App\Infrastructure\Persistence\ContactRepository;
use App\Support\Clock;
use App\Support\Uuid;

/**
 * Kontaktfotos (docs/CONTACTS_CONCEPT.md, Abschnitte 4.6 und 5.5).
 *
 * Das Foto selbst steht ausschließlich in der vCard (PHOTO). contact_photos hält nur ein
 * abgeleitetes Vorschaubild (JPEG, höchstens 256 × 256 Pixel) unter
 * APP_DOCUMENTS_PATH/contact-photos/<Kontakt-ID>/<UUID>.jpg, damit Listen und Kopfbereiche nie
 * die vCard laden. Erkennung über finfo (JPEG, PNG, GIF), Verarbeitung über GD. Fotos als
 * externe URL werden nie abgerufen. Ohne GD bleibt die Seite funktionsfähig (Platzhalter);
 * nur neue Fotos können dann nicht übernommen werden.
 */
final readonly class ContactPhotoService
{
    public const MAX_UPLOAD_BYTES = 10_485_760;
    public const MAX_PHOTO_BYTES = 1_048_576;
    public const MAX_PHOTO_EDGE = 1024;
    public const THUMBNAIL_EDGE = 256;
    private const FOLDER = 'contact-photos';
    private const MIME_TYPES = ['image/jpeg', 'image/png', 'image/gif'];

    public function __construct(private ContactRepository $contacts, private AttachmentStore $store)
    {
    }

    public static function available(): bool
    {
        return function_exists('imagecreatefromstring') && function_exists('imagejpeg') && function_exists('imagecreatetruecolor');
    }

    /**
     * Prüft ein hochgeladenes Bild und liefert das für die vCard verkleinerte JPEG
     * (höchstens 1024 Pixel Kantenlänge und 1 MiB).
     */
    public function prepareUpload(string $bytes): string
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_UPLOAD_BYTES) {
            throw new ContactValidationException(['Das Foto muss zwischen 1 Byte und 10 MiB groß sein.']);
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (!in_array($mime, self::MIME_TYPES, true)) {
            throw new ContactValidationException(['Erlaubt sind Fotos im Format JPEG, PNG oder GIF.']);
        }
        if (!self::available()) {
            throw new ContactValidationException(['Die Bildverarbeitung (PHP-Erweiterung GD) ist auf dem Server nicht verfügbar.']);
        }
        foreach ([85, 75, 60, 45] as $quality) {
            $jpeg = $this->resize($bytes, self::MAX_PHOTO_EDGE, $quality, false);
            if (strlen($jpeg) <= self::MAX_PHOTO_BYTES) {
                return $jpeg;
            }
        }
        throw new ContactValidationException(['Das Foto ist auch verkleinert größer als 1 MiB.']);
    }

    /**
     * Gleicht das Vorschaubild mit dem Foto der vCard ab (nach jeder Speicherung). Fehler bei
     * fremden, nicht lesbaren Fotos führen nicht zum Abbruch; der Kontakt zeigt dann den Platzhalter.
     */
    public function refresh(string $contactId, VCardDocument $card): void
    {
        $data = $card->photoData();
        $current = $this->contacts->photo($contactId);
        if ($data === null) {
            if ($current !== null) {
                $this->contacts->deletePhoto($contactId);
                $this->discard((string) $current['storage_path']);
            }
            return;
        }
        $sha = hash('sha256', $data);
        if ($current !== null && $current['source_sha256'] === $sha) {
            return;
        }
        if (!self::available()) {
            return;
        }
        try {
            $thumbnail = $this->resize($data, self::THUMBNAIL_EDGE, 82, true);
        } catch (ContactValidationException) {
            return;
        }
        $path = $this->store->storeContents($thumbnail, self::FOLDER . '/' . $contactId, Uuid::v4(), 'jpg');
        $this->contacts->savePhoto(['contact_id' => $contactId, 'source_sha256' => $sha, 'storage_path' => $path, 'created_at' => Clock::now()]);
        if ($current !== null) {
            $this->discard((string) $current['storage_path']);
        }
    }

    /** Vorschaubild als JPEG oder null (Platzhalter). Erzeugt fehlende Vorschauen bei Bedarf. */
    public function thumbnail(string $contactId, ?VCardDocument $card = null): ?string
    {
        $row = $this->contacts->photo($contactId);
        if ($row === null && $card !== null && $card->photoData() !== null) {
            $this->refresh($contactId, $card);
            $row = $this->contacts->photo($contactId);
        }
        if ($row === null) {
            return null;
        }
        try {
            return $this->store->read((string) $row['storage_path']);
        } catch (\RuntimeException) {
            return null;
        }
    }

    /** Entfernt die Vorschaudatei (nach dem Löschen eines Kontakts). */
    public function discard(string $path): void
    {
        try {
            $this->store->delete($path);
        } catch (\RuntimeException) {
            // Verwaiste Dateien sind unkritisch; storage:check und die Datenbereinigung erfassen sie.
        }
    }

    private function resize(string $bytes, int $edge, int $quality, bool $square): string
    {
        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            throw new ContactValidationException(['Das Foto konnte nicht gelesen werden.']);
        }
        try {
            $width = imagesx($source);
            $height = imagesy($source);
            if ($width < 1 || $height < 1 || $width * $height > 40_000_000) {
                throw new ContactValidationException(['Das Foto hat ungültige Abmessungen.']);
            }
            $sourceX = 0;
            $sourceY = 0;
            $sourceWidth = $width;
            $sourceHeight = $height;
            if ($square) {
                $side = min($width, $height);
                $sourceX = intdiv($width - $side, 2);
                $sourceY = intdiv($height - $side, 2);
                $sourceWidth = $sourceHeight = $side;
            }
            $scale = min(1, $edge / max($sourceWidth, $sourceHeight));
            $targetWidth = max(1, (int) round($sourceWidth * $scale));
            $targetHeight = max(1, (int) round($sourceHeight * $scale));
            $target = imagecreatetruecolor($targetWidth, $targetHeight);
            // Transparenz (PNG/GIF) auf Weiß.
            imagefill($target, 0, 0, (int) imagecolorallocate($target, 255, 255, 255));
            imagecopyresampled($target, $source, 0, 0, $sourceX, $sourceY, $targetWidth, $targetHeight, $sourceWidth, $sourceHeight);
            ob_start();
            imagejpeg($target, null, $quality);
            $jpeg = (string) ob_get_clean();
            imagedestroy($target);
            return $jpeg;
        } finally {
            imagedestroy($source);
        }
    }
}
