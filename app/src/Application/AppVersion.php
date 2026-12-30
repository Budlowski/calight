<?php

declare(strict_types=1);

namespace App\Application;

/**
 * Programmversion von Calight (OPS-005).
 *
 * Einzige Quelle ist der Git-Tag des Releases: deploy/export-release.sh leitet daraus die Version ab, schreibt sie in
 * RELEASE, deploy/build-image.sh setzt sie als APP_VERSION ins Image. Im Code wird keine Versionsnummer gepflegt.
 *
 * Arten: Entwicklungsstand (APP_VERSION leer oder „dev“, z. B. calight-dev mit eingebundenem Quellcode),
 * Probebuild (git-<Commit>), Release Candidate (1.0.0-rc.1) und stabile Version (1.0.0).
 */
final readonly class AppVersion
{
    public const DEVELOPMENT = 'development';
    public const BUILD = 'build';
    public const RELEASE_CANDIDATE = 'release-candidate';
    public const STABLE = 'stable';

    private function __construct(public string $version, public string $channel)
    {
    }

    public static function fromEnvironment(): self
    {
        return self::fromString((string) (getenv('APP_VERSION') ?: ''));
    }

    public static function fromString(string $value): self
    {
        $value = trim($value);
        if (preg_match('/^\d+\.\d+\.\d+$/', $value) === 1) {
            return new self($value, self::STABLE);
        }
        if (preg_match('/^\d+\.\d+\.\d+-rc\.\d+$/', $value) === 1) {
            return new self($value, self::RELEASE_CANDIDATE);
        }
        if (preg_match('/^git-[0-9a-f]{7,40}$/', $value) === 1) {
            return new self($value, self::BUILD);
        }
        return new self('dev', self::DEVELOPMENT);
    }

    /** Anzeige, z. B. „1.0.0“, „1.0.0-rc.1 (Release Candidate)“, „Entwicklungsstand“. */
    public function label(): string
    {
        return match ($this->channel) {
            self::STABLE => $this->version,
            self::RELEASE_CANDIDATE => $this->version . ' (Release Candidate)',
            self::BUILD => $this->version . ' (Probebuild)',
            default => 'Entwicklungsstand',
        };
    }

    /** Wert für Manifeste (Gesamtsicherung): echte Version oder „dev“. */
    public function forManifest(): string
    {
        return $this->version;
    }

    public function isRelease(): bool
    {
        return $this->channel === self::STABLE || $this->channel === self::RELEASE_CANDIDATE;
    }
}
