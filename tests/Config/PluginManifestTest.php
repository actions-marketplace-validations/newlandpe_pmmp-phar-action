<?php

declare(strict_types=1);

namespace Newlandpe\PharAction\Tests\Config;

use Newlandpe\PharAction\BuildException;
use Newlandpe\PharAction\Config\PluginManifest;
use Newlandpe\PharAction\Reporting\Reporter;
use Newlandpe\PharAction\Tests\TestCase;

final class PluginManifestTest extends TestCase
{
    public function testPluginYmlHonoursSrcNamespacePrefix(): void
    {
        $manifest = PluginManifest::parse(
            "name: X\nversion: 1\nmain: a\\b\\Main\napi: 5.0.0\nsrc-namespace-prefix: a\\b\n",
            new Reporter()
        );

        self::assertSame('a\b\\', $manifest->namespacePrefix());
        self::assertSame('src/Main.php', $manifest->classFile($manifest->main));
    }

    public function testPluginYmlWithoutApiIsRejected(): void
    {
        $this->expectException(BuildException::class);
        PluginManifest::parse("name: X\nversion: 1\nmain: a\\Main\n", new Reporter());
    }

    public function testPluginYmlParsesDependAndSoftdepend(): void
    {
        $yaml = "name: X\nversion: 1\nmain: a\\Main\napi: 5.0.0\ndepend: CoreAPI\nsoftdepend:\n  - EconomyAPI\n  - CoreAPI\n";
        $manifest = PluginManifest::parse($yaml, new Reporter());

        self::assertSame(['CoreAPI'], $manifest->depends);
        self::assertSame(['EconomyAPI', 'CoreAPI'], $manifest->softDepends);
        self::assertSame(['CoreAPI', 'EconomyAPI'], $manifest->allDepends());
    }
}
