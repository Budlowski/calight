<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Application\AppVersion;
use App\Tests\TestCase;

/** Versionsarten (OPS-005): Entwicklungsstand, Probebuild, Release Candidate, stabile Version. */
final class AppVersionTest extends TestCase
{
    public function testVersionKindsAreDerivedFromTheReleaseVersionOnly(): void
    {
        $cases = [
            ['1.0.0', AppVersion::STABLE, '1.0.0', '1.0.0', true],
            ['1.2.10', AppVersion::STABLE, '1.2.10', '1.2.10', true],
            ['1.0.0-rc.1', AppVersion::RELEASE_CANDIDATE, '1.0.0-rc.1', '1.0.0-rc.1 (Release Candidate)', true],
            ['git-25a5b8eca3d8', AppVersion::BUILD, 'git-25a5b8eca3d8', 'git-25a5b8eca3d8 (Probebuild)', false],
            ['dev', AppVersion::DEVELOPMENT, 'dev', 'Entwicklungsstand', false],
            ['', AppVersion::DEVELOPMENT, 'dev', 'Entwicklungsstand', false],
            // Unbekannte oder manipulierte Werte gelten nie als Release.
            ['latest', AppVersion::DEVELOPMENT, 'dev', 'Entwicklungsstand', false],
            ['1.0', AppVersion::DEVELOPMENT, 'dev', 'Entwicklungsstand', false],
            ['1.0.0-beta', AppVersion::DEVELOPMENT, 'dev', 'Entwicklungsstand', false],
            ['<script>', AppVersion::DEVELOPMENT, 'dev', 'Entwicklungsstand', false],
        ];
        foreach ($cases as [$input, $channel, $manifest, $label, $release]) {
            $version = AppVersion::fromString($input);
            $this->assertSame([$channel, $manifest, $label, $release], [$version->channel, $version->forManifest(), $version->label(), $version->isRelease()], $input);
        }
    }
}
