<?php

declare(strict_types=1);

use PharAction\Builder;
use PharAction\Git;
use PharAction\PharWriter;
use PharAction\PhpStan;
use PharAction\PluginDepResolver;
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
    same('Demo', $plugin['project']);
    same('plugin', $plugin['type']);
    same(['5.0.0'], $plugin['apis']);
    same(filesize($plugin['path']), $plugin['size']);
    same(hash_file('sha256', $plugin['path']), $plugin['sha256']);
    same([], $plugin['virions']);
    same(['enabled' => false, 'pmmp' => null, 'issues' => 0], $plugin['phpstan']);
    same([], $plugin['findings']);
    same('virion', $virion['type']);
    same([], $virion['apis']);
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

test('Builder resolves depend/softdepend from sibling workspace projects', function (): void {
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

    $root = fixture([
        'core/plugin.yml' => "name: CoreAPI\nversion: 1.0.0\nmain: core\\CorePlugin\napi: 5.0.0\n",
        'core/src/core/CorePlugin.php' => "<?php\nnamespace core;\nuse pocketmine\\plugin\\PluginBase;\nclass CorePlugin extends PluginBase { public function hello(): string { return 'hi'; } }\n",
        'addon/plugin.yml' => "name: Addon\nversion: 1.0.0\nmain: addon\\Main\napi: 5.0.0\ndepend: [CoreAPI]\n",
        'addon/src/addon/Main.php' => <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace addon;
            use core\CorePlugin;
            use pocketmine\plugin\PluginBase;
            final class Main extends PluginBase {
                public function greet(CorePlugin $core): void {
                    $this->getLogger()->info($core->hello());
                }
            }
            PHP,
    ]);

    $coreProject = new ProjectConfig('CoreAPI', 'core');
    $addonProject = new ProjectConfig('Addon', 'addon');
    $work = fixture([]);
    $reporter = new Reporter();
    $git = new Git();
    $phpstan = new PhpStan(new PmmpResolver($git, $reporter, $work), $reporter, $root, $work, '5', '', $pmmp);
    $builder = new Builder($root, "$root/build", $work, $reporter, $git, '', '', '', $phpstan, null, [], [$coreProject, $addonProject]);

    $built = $builder->build($addonProject);
    same([], $reporter->warnings());
    same(true, is_file($built['path']));
});

test('Builder resolves depend and softdepend via extraDeps PHAR and lint.phpstanDeps GitHub repo', function (): void {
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
    $repoDir = "$remote/o/depgit.git";
    mkdir("$repoDir/src/depgit", 0777, true);
    file_put_contents("$repoDir/plugin.yml", "name: DepGit\nversion: 1.0.0\nmain: depgit\\Api\napi: 5.0.0\n");
    file_put_contents("$repoDir/src/depgit/Api.php", "<?php\nnamespace depgit;\nclass Api { public function tag(): string { return 'git'; } }\n");
    $gitCmd = 'git -C ' . escapeshellarg($repoDir) . ' -c user.name=t -c user.email=t@t -c commit.gpgsign=false -c tag.gpgsign=false';
    exec("$gitCmd init -q && $gitCmd add . && $gitCmd commit -qm a && $gitCmd tag 1.0.0");

    $root = fixture([
        'plugin.yml' => "name: Demo\nversion: 1.0.0\nmain: demo\\Main\napi: 5.0.0\ndepend: [DepPhar]\nsoftdepend: [DepGit]\n",
        'src/demo/Main.php' => <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace demo;
            use depgit\Api;
            use depphar\Service;
            use pocketmine\plugin\PluginBase;
            final class Main extends PluginBase {
                public function runBoth(Service $svc, Api $api): void {
                    $this->getLogger()->info($svc->name() . $api->tag());
                }
            }
            PHP,
    ]);
    PharWriter::write("$root/DepPhar.phar", [
        'plugin.yml' => "name: DepPhar\nversion: 1.0.0\nmain: depphar\\Service\napi: 5.0.0\n",
        'src/depphar/Service.php' => "<?php\nnamespace depphar;\nclass Service { public function name(): string { return 'phar'; } }\n",
    ], ['name' => 'DepPhar'], '<?php __HALT_COMPILER();', false);

    $work = fixture([]);
    $reporter = new Reporter();
    $git = new Git("file://$remote");
    $phpstan = new PhpStan(new PmmpResolver($git, $reporter, $work), $reporter, $root, $work, '5', '', $pmmp);
    $pluginDeps = new PluginDepResolver($git, $reporter, $root, $work);
    $builder = new Builder($root, "$root/build", $work, $reporter, $git, '', '', '', $phpstan, $pluginDeps, ["$root/DepPhar.phar"]);

    $built = $builder->build(new ProjectConfig('Demo', '', [
        'lint' => ['phpstanDeps' => ['o/depgit']],
    ]));
    same([], $reporter->warnings());
    same(true, is_file($built['path']));
});

test('PHPStan failOnError tracks errors independently of Linter warnings', function (): void {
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

    // Case 1: clean PHPStan types, but closing PHP tag triggers Linter warning only.
    $rootClean = fixture([
        'plugin.yml' => "name: Clean\nversion: 1.0.0\nmain: clean\\Main\napi: 5.0.0\n",
        'src/clean/Main.php' => "<?php\ndeclare(strict_types=1);\nnamespace clean;\nuse pocketmine\\plugin\\PluginBase;\nfinal class Main extends PluginBase {}\n?>\n",
    ]);
    $work1 = fixture([]);
    $rep1 = new Reporter();
    $git1 = new Git();
    $stan1 = new PhpStan(new PmmpResolver($git1, $rep1, $work1), $rep1, $rootClean, $work1, '5', '', $pmmp, null, null, 600, true);
    ob_start();
    (new Builder($rootClean, "$rootClean/build", $work1, $rep1, $git1, '', '', '', $stan1))->build(new ProjectConfig('Clean', ''));
    ob_end_clean();
    same(1, count($rep1->warnings()));
    same([], $rep1->findings('phpstan'));

    // Case 2: undefined method triggers PHPStan error finding without polluting warnings.
    $rootBad = fixture([
        'plugin.yml' => "name: Bad\nversion: 1.0.0\nmain: bad\\Main\napi: 5.0.0\n",
        'src/bad/Main.php' => <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace bad;
            use pocketmine\plugin\PluginBase;
            final class Main extends PluginBase {
                public function onEnable(): void {
                    $this->getLogger()->missingMethod();
                }
            }
            PHP,
    ]);
    $work2 = fixture([]);
    $rep2 = new Reporter();
    $git2 = new Git();
    $stan2 = new PhpStan(new PmmpResolver($git2, $rep2, $work2), $rep2, $rootBad, $work2, '5', '', $pmmp, null, null, 600, true);
    ob_start();
    $builtBad = (new Builder($rootBad, "$rootBad/build", $work2, $rep2, $git2, '', '', '', $stan2))->build(new ProjectConfig('Bad', ''));
    ob_end_clean();
    same([], $rep2->warnings());
    same(1, count($rep2->findings('phpstan')));
    same('error', $rep2->findings('phpstan')[0]['severity']);
    same(['enabled' => true, 'pmmp' => 'PocketMine-MP.phar', 'issues' => 1], $builtBad['phpstan']);
    same($rep2->findings('phpstan'), $builtBad['findings']);
});
