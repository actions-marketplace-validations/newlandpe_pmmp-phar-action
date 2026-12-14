<?php

declare(strict_types=1);

use PharAction\Builder;
use PharAction\Git;
use PharAction\ProjectConfig;
use PharAction\Reporter;

test('a plugin and a virion are built into PHARs', function (): void {
    $root = fixture([
        'plugin.yml' => "name: Demo\nversion: 1.0.0\nmain: demo\\Main\napi: 5.0.0\n",
        'src/demo/Main.php' => '<?php namespace demo; class Main {}',
        'resources/config.yml' => 'a: 1',
        'lib/virion.yml' => "name: L\nversion: 2.0.0\nantigen: v\\L\n",
        'lib/src/v/L/L.php' => '<?php namespace v\L; class L {}',
    ]);
    $builder = new Builder($root, "$root/build", fixture([]), new Reporter(), new Git());

    $plugin = $builder->build(new ProjectConfig('Demo', ''));
    $virion = $builder->build(new ProjectConfig('L', 'lib', ['type' => 'library']));

    same(true, is_file("phar://{$plugin['path']}/src/demo/Main.php"));
    same(true, is_file("phar://{$plugin['path']}/resources/config.yml"));
    same(true, is_file("phar://{$virion['path']}/src/v/L/L.php"));
    same('2.0.0', $virion['version']);
    same(hash_file('sha256', $plugin['path']), substr((string) file_get_contents($plugin['path'] . '.sha256'), 0, 64));
});
