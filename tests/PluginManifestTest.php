<?php

declare(strict_types=1);

use PharAction\BuildException;
use PharAction\PluginManifest;
use PharAction\Reporter;

test('plugin.yml honours src-namespace-prefix', function (): void {
    $manifest = PluginManifest::parse("name: X\nversion: 1\nmain: a\\b\\Main\napi: 5.0.0\nsrc-namespace-prefix: a\\b\n", new Reporter());
    same('a\b\\', $manifest->namespacePrefix());
    same('src/Main.php', $manifest->classFile($manifest->main));
});

test('plugin.yml without api is rejected', function (): void {
    try {
        PluginManifest::parse("name: X\nversion: 1\nmain: a\\Main\n", new Reporter());
    } catch (BuildException) {
        return;
    }
    throw new RuntimeException('accepted');
});

test('plugin.yml parses depend and softdepend', function (): void {
    $yaml = "name: X\nversion: 1\nmain: a\\Main\napi: 5.0.0\ndepend: CoreAPI\nsoftdepend:\n  - EconomyAPI\n  - CoreAPI\n";
    $manifest = PluginManifest::parse($yaml, new Reporter());
    same(['CoreAPI'], $manifest->depends);
    same(['EconomyAPI', 'CoreAPI'], $manifest->softDepends);
    same(['CoreAPI', 'EconomyAPI'], $manifest->allDepends());
});
