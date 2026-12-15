<?php

declare(strict_types=1);

use PharAction\Builder;
use PharAction\Git;
use PharAction\PharWriter;
use PharAction\PhpStan;
use PharAction\PmmpResolver;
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

test('Builder runs PHPStan before shading virions and vendor packages', function (): void {
    $pmmp = fixture([]) . '/PocketMine-MP.phar';
    PharWriter::write($pmmp, [
        'vendor/autoload.php' => <<<'PHP'
            <?php
            spl_autoload_register(static function (string $class): void {
                if (str_starts_with($class, 'pocketmine\\')) {
                    $file = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen('pocketmine\\'))) . '.php';
                    if (is_file($file)) {
                        require $file;
                    }
                }
            });
            PHP,
        'src/plugin/Logger.php' => "<?php\nnamespace pocketmine\\plugin;\nclass Logger { public function info(string \$message): void {} }\n",
        'src/plugin/PluginBase.php' => "<?php\nnamespace pocketmine\\plugin;\nclass PluginBase { public function getLogger(): Logger { return new Logger(); } }\n",
    ], ['name' => 'PocketMine-MP'], '<?php __HALT_COMPILER();', false);

    $remote = fixture([]);
    $virionDir = "$remote/o/v.git";
    mkdir("$virionDir/src/v/Lib", 0777, true);
    file_put_contents("$virionDir/virion.yml", "name: Lib\nversion: 1.0.0\nantigen: v\\Lib\n");
    file_put_contents("$virionDir/src/v/Lib/Helper.php", "<?php\nnamespace v\\Lib;\nclass Helper { public function greet(): string { return 'hi'; } }\n");
    $gitCmd = 'git -C ' . escapeshellarg($virionDir) . ' -c user.name=t -c user.email=t@t -c commit.gpgsign=false -c tag.gpgsign=false';
    exec("$gitCmd init -q && $gitCmd add . && $gitCmd commit -qm a && $gitCmd tag 1.0.0");

    $root = fixture([
        'pkg/composer.json' => '{"name":"t/pkg","version":"1.0.0","autoload":{"psr-4":{"Pkg\\\\":"src/"}}}',
        'pkg/src/Client.php' => "<?php\nnamespace Pkg;\nclass Client { public function ping(): string { return 'pong'; } }\n",
        'plugin/plugin.yml' => "name: Demo\nversion: 1.0.0\nmain: demo\\Main\napi: 5.0.0\n",
        'plugin/composer.json' => json_encode([
            'require' => ['t/pkg' => '^1.0'],
            'repositories' => [
                ['packagist.org' => false],
                ['type' => 'path', 'url' => '../pkg', 'options' => ['symlink' => false]],
            ],
        ]),
        'plugin/src/demo/Main.php' => <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace demo;
            use Pkg\Client;
            use pocketmine\plugin\PluginBase;
            use v\Lib\Helper;
            final class Main extends PluginBase {
                public function runCheck(Helper $helper, Client $client): void {
                    $this->getLogger()->info($helper->greet() . $client->ping());
                }
            }
            PHP,
    ]);

    $work = fixture([]);
    $reporter = new Reporter();
    $git = new Git("file://$remote");
    $phpstan = new PhpStan(new PmmpResolver($git, $reporter, $work), $reporter, "$root/plugin", $work, '5', '', $pmmp);
    $builder = new Builder("$root/plugin", "$root/build", $work, $reporter, $git, '', '', '', $phpstan);

    $built = $builder->build(new ProjectConfig('Demo', '', [
        'libs' => [['src' => 'o/v/Lib', 'version' => '^1.0']],
        'shadeVendor' => true,
    ]));

    same([], $reporter->warnings());
    $shadedMain = (string) file_get_contents("phar://{$built['path']}/src/demo/Main.php");
    same(true, str_contains($shadedMain, 'demo\\libs\\v\\Lib\\Helper'));
    same(true, str_contains($shadedMain, 'demo\\vendor\\Pkg\\Client'));
});

test('lint.phpstan false skips PHPStan analysis', function (): void {
    $pmmp = fixture([]) . '/PocketMine-MP.phar';
    PharWriter::write($pmmp, ['vendor/autoload.php' => "<?php\n"], ['name' => 'PocketMine-MP'], '<?php __HALT_COMPILER();', false);

    $root = fixture([
        'plugin.yml' => "name: Demo\nversion: 1.0.0\nmain: demo\\Main\napi: 5.0.0\n",
        'src/demo/Main.php' => <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace demo;
            final class Main {
                public function bad(): void {
                    $this->doesNotExist();
                }
            }
            PHP,
    ]);

    $work = fixture([]);
    $reporter = new Reporter();
    $git = new Git();
    $phpstan = new PhpStan(new PmmpResolver($git, $reporter, $work), $reporter, $root, $work, '5', '', $pmmp);
    $builder = new Builder($root, "$root/build", $work, $reporter, $git, '', '', '', $phpstan);

    $builder->build(new ProjectConfig('Demo', '', ['lint' => ['phpstan' => false]]));
    same([], $reporter->warnings());
});
