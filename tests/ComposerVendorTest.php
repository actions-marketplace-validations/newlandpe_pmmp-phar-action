<?php

declare(strict_types=1);

use PharAction\ComposerVendor;
use PharAction\Reporter;

test('dev requirements with missing extensions do not block the install', function (): void {
    $root = fixture([
        'runtime/composer.json' => '{"name":"t/runtime","version":"1.0.0","require":{"ext-grpc":"*"},"autoload":{"psr-4":{"R\\\\":""}}}',
        'runtime/R.php' => '<?php namespace R; class R {}',
        'server/composer.json' => '{"name":"pocketmine/pocketmine-mp","version":"5.0.0","require":{"ext-chunkutils2":"^0.3"}}',
        'plugin/composer.json' => json_encode([
            'require' => ['ext-grpc' => '*', 't/runtime' => '^1.0'],
            'require-dev' => ['pocketmine/pocketmine-mp' => '^5.0'],
            'repositories' => [
                ['packagist.org' => false],
                ['type' => 'path', 'url' => '../runtime', 'options' => ['symlink' => false]],
                ['type' => 'path', 'url' => '../server'],
            ],
        ]),
    ]);
    $files = (new ComposerVendor(new Reporter(), fixture([])))->install("$root/plugin", 'demo\\');
    same(true, str_contains($files['vendor/autoload.php'], 'ComposerAutoloaderInit' . md5('demo\\')));
    same(true, isset($files['vendor/autoload.php'], $files['vendor/t/runtime/R.php']));
});
