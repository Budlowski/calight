<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Contact\VCardDocument;
use PDO;
use Throwable;

/**
 * Berechnet die abgeleiteten Index- und Anzeigespalten aller Kontakte neu, wenn sich die
 * Ableitungsregeln geändert haben (z. B. bevorzugte Telefonnummer, Dubletten). Die vCard,
 * Version und Änderungszeit bleiben unverändert – es ändert sich nur die Darstellung.
 * Läuft einmal je Regelstand (operational_settings `contacts.index_version`).
 */
final class ContactIndexRefresher
{
    /** Erhöhen, wenn VCardDocument::index() anders ableitet. */
    public const VERSION = 2;
    private const SETTING = 'contacts.index_version';
    private const COLUMNS = ['kind', 'vcard_version', 'uid', 'display_name', 'sort_name', 'organization', 'search_text',
        'primary_email', 'primary_phone', 'primary_postal_code', 'primary_city'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return int Anzahl geänderter Kontakte, -1 wenn bereits aktuell */
    public function refreshIfOutdated(): int
    {
        try {
            $statement = $this->pdo->prepare('SELECT setting_value FROM operational_settings WHERE setting_key = :key');
            $statement->execute(['key' => self::SETTING]);
            if ((int) $statement->fetchColumn() >= self::VERSION) {
                return -1;
            }
        } catch (Throwable) {
            return -1; // Schema noch nicht migriert
        }
        return $this->refresh();
    }

    public function refresh(): int
    {
        $changed = 0;
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $update = $this->pdo->prepare('UPDATE contacts SET ' . implode(', ', array_map(static fn (string $c): string => "{$c} = :{$c}", self::COLUMNS)) . ' WHERE id = :id');
            foreach ($this->pdo->query('SELECT id, vcard, ' . implode(', ', self::COLUMNS) . ' FROM contacts')->fetchAll(PDO::FETCH_ASSOC) as $row) {
                try {
                    $index = VCardDocument::parse((string) $row['vcard'])->index();
                } catch (Throwable) {
                    continue; // beschädigte vCard: bisherigen Index behalten
                }
                $values = array_intersect_key($index, array_flip(self::COLUMNS));
                // Art und UID ändern sich hier nie (Trigger, Eindeutigkeit); nur Anzeige und Suche.
                $values['kind'] = $row['kind'];
                $values['uid'] = $row['uid'];
                if (array_diff_assoc(array_map('strval', $values), array_map('strval', array_intersect_key($row, $values))) === []) {
                    continue;
                }
                $update->execute($values + ['id' => $row['id']]);
                $changed++;
            }
            $this->pdo->prepare('INSERT INTO operational_settings (setting_key, setting_value, updated_by_user_id, updated_at) VALUES (:key, :value, NULL, :now)
                ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value, updated_at = excluded.updated_at')
                ->execute(['key' => self::SETTING, 'value' => (string) self::VERSION, 'now' => \App\Support\Clock::now()]);
            $this->pdo->exec('COMMIT');
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK');
            }
            throw $exception;
        }
        return $changed;
    }
}
