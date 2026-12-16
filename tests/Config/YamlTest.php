<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Tests\Config;

use ChernegaSergiy\PharAction\BuildException;
use ChernegaSergiy\PharAction\Config\Yaml;
use ChernegaSergiy\PharAction\Tests\TestCase;

final class YamlTest extends TestCase
{
    public function testParsesValidYamlMapping(): void
    {
        $parsed = Yaml::parse("name: Demo\napi: [5.0.0]\n", 'plugin.yml');

        self::assertSame(['name' => 'Demo', 'api' => ['5.0.0']], $parsed);
    }

    public function testRejectsNonMappingYaml(): void
    {
        $this->expectException(BuildException::class);
        $this->expectExceptionMessage('plugin.yml is not a valid YAML mapping');

        Yaml::parse('just a scalar', 'plugin.yml');
    }

    public function testRejectsInvalidYamlSyntax(): void
    {
        $this->expectException(BuildException::class);
        $this->expectExceptionMessage('broken.yml is not a valid YAML mapping');

        Yaml::parse("a: [unclosed\n", 'broken.yml');
    }

    public function testReadsYamlFromFile(): void
    {
        $root = $this->fixture([
            'config.yml' => "key: value\n",
        ]);

        self::assertSame(['key' => 'value'], Yaml::file("$root/config.yml"));
    }

    public function testThrowsOnMissingFile(): void
    {
        $root = $this->fixture();

        $this->expectException(BuildException::class);
        $this->expectExceptionMessage('Missing file:');

        Yaml::file("$root/missing.yml");
    }
}
