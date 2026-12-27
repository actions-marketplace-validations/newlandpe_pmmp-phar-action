<?php

declare(strict_types=1);

namespace Newlandpe\PharAction\Tests;

use Newlandpe\PharAction\Analysis\PhpStan;
use Newlandpe\PharAction\Analysis\PluginDepResolver;
use Newlandpe\PharAction\Analysis\PmmpResolver;
use Newlandpe\PharAction\Builder;
use Newlandpe\PharAction\Config\ProjectConfig;
use Newlandpe\PharAction\Reporting\Reporter;
use Newlandpe\PharAction\Support\Git;

final class BuilderTest extends TestCase
{
    public function testAPluginAndAVirionAreBuiltIntoPhars(): void
    {
        $root = $this->fixture([
            'plugin.yml' => "name: Demo\nversion: 1.0.0\nmain: demo\\Main\napi: 5.0.0\n",
            'src/demo/Main.php' => '<?php namespace demo; class Main {}',
            'resources/config.yml' => 'a: 1',
            'lib/virion.yml' => "name: L\nversion: 2.0.0\nantigen: v\\L\n",
            'lib/src/v/L/L.php' => '<?php namespace v\L; class L {}',
        ]);
        $builder = new Builder($root, "$root/build", $this->fixture(), new Reporter(), new Git());

        ob_start();
        $plugin = $builder->build(new ProjectConfig('Demo', ''));
        $virion = $builder->build(new ProjectConfig('L', 'lib', ['type' => 'library']));
        ob_end_clean();

        self::assertFileExists("phar://{$plugin['path']}/src/demo/Main.php");
        self::assertFileExists("phar://{$plugin['path']}/resources/config.yml");
        self::assertFileExists("phar://{$virion['path']}/src/v/L/L.php");
        self::assertSame('2.0.0', $virion['version']);
        self::assertSame(hash_file('sha256', (string) $plugin['path']), substr((string) file_get_contents($plugin['path'] . '.sha256'), 0, 64));
        self::assertSame('Demo', $plugin['project']);
        self::assertSame('plugin', $plugin['type']);
        self::assertSame(['5.0.0'], $plugin['apis']);
        self::assertSame(filesize((string) $plugin['path']), $plugin['size']);
        self::assertSame(hash_file('sha256', (string) $plugin['path']), $plugin['sha256']);
        self::assertSame([], $plugin['virions']);
        self::assertSame(['enabled' => false, 'pmmp' => null, 'issues' => 0], $plugin['phpstan']);
        self::assertSame([], $plugin['findings']);
        self::assertSame('virion', $virion['type']);
        self::assertSame([], $virion['apis']);
    }

    public function testRunsPhpstanBeforeShadingVirionsAndVendorPackages(): void
    {
        $pmmp = $this->fixture() . '/PocketMine-MP.phar';
        $this->mockPocketMinePhar($pmmp);

        $remote = $this->fixture();
        $this->gitRepository($remote, 'o/v', [
            'virion.yml' => "name: Lib\nversion: 1.0.0\nantigen: v\\Lib\n",
            'src/v/Lib/Helper.php' => "<?php\nnamespace v\\Lib;\nclass Helper { public function greet(): string { return 'hi'; } }\n",
        ]);

        $root = $this->fixture([
            'pkg/composer.json' => '{"name":"t/pkg","version":"1.0.0","autoload":{"psr-4":{"Pkg\\\\":"src/"}}}',
            'pkg/src/Client.php' => "<?php\nnamespace Pkg;\nclass Client { public function ping(): string { return 'pong'; } }\n",
            'plugin/plugin.yml' => "name: Demo\nversion: 1.0.0\nmain: demo\\Main\napi: 5.0.0\n",
            'plugin/composer.json' => (string) json_encode([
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

        $work = $this->fixture();
        $reporter = new Reporter();
        $git = new Git("file://$remote");
        $phpstan = new PhpStan(new PmmpResolver($git, $reporter, $work), $reporter, "$root/plugin", $work, '5', '', $pmmp);
        $builder = new Builder("$root/plugin", "$root/build", $work, $reporter, $git, '', '', '', $phpstan);

        ob_start();
        $built = $builder->build(new ProjectConfig('Demo', '', [
            'libs' => [['src' => 'o/v/Lib', 'version' => '^1.0']],
            'shadeVendor' => true,
        ]));
        ob_end_clean();

        self::assertSame([], $reporter->warnings());
        $shadedMain = (string) file_get_contents("phar://{$built['path']}/src/demo/Main.php");
        self::assertStringContainsString('demo\\libs\\v\\Lib\\Helper', $shadedMain);
        self::assertStringContainsString('demo\\vendor\\Pkg\\Client', $shadedMain);
    }

    public function testBundlesComposerVirionsIntoThePluginNamespace(): void
    {
        $root = $this->fixture([
            'virion/composer.json' => (string) json_encode([
                'name' => 't/virion',
                'version' => '1.0.0',
                'require' => ['pocketmine/pocketmine-mp' => '^5.0'],
                'autoload' => ['psr-4' => ['Vir\\' => 'src/']],
                'extra' => ['virion' => ['spec' => '3.1', 'namespace-root' => 'Vir']],
            ]),
            'virion/src/Tool.php' => "<?php\nnamespace Vir;\nclass Tool {}\n",
            'plugin/plugin.yml' => "name: Demo\nversion: 1.0.0\nmain: demo\\Main\napi: 5.0.0\n",
            'plugin/composer.json' => (string) json_encode([
                'require' => ['t/virion' => '^1.0'],
                'repositories' => [
                    ['packagist.org' => false],
                    ['type' => 'path', 'url' => '../virion', 'options' => ['symlink' => false]],
                ],
            ]),
            'plugin/src/demo/Main.php' => "<?php\nnamespace demo;\nuse Vir\\Tool;\nclass Main { public function tool(): Tool { return new Tool(); } }\n",
        ]);
        $builder = new Builder("$root/plugin", "$root/build", $this->fixture(), new Reporter(), new Git());

        ob_start();
        try {
            $built = $builder->build(new ProjectConfig('Demo', ''));
        } finally {
            ob_end_clean();
        }

        self::assertFileExists("phar://{$built['path']}/src/demo/libs/Vir/Tool.php");
        self::assertStringContainsString(
            'namespace demo\\libs\\Vir;',
            (string) file_get_contents("phar://{$built['path']}/src/demo/libs/Vir/Tool.php")
        );
        self::assertFileDoesNotExist("phar://{$built['path']}/vendor/t/virion/src/Tool.php");
        self::assertStringContainsString(
            'use demo\\libs\\Vir\\Tool;',
            (string) file_get_contents("phar://{$built['path']}/src/demo/Main.php")
        );
    }

    public function testLintPhpstanFalseSkipsPhpstanAnalysis(): void
    {
        $pmmp = $this->fixture() . '/PocketMine-MP.phar';
        $this->mockPocketMinePhar($pmmp);

        $root = $this->fixture([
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

        $work = $this->fixture();
        $reporter = new Reporter();
        $git = new Git();
        $phpstan = new PhpStan(new PmmpResolver($git, $reporter, $work), $reporter, $root, $work, '5', '', $pmmp);
        $builder = new Builder($root, "$root/build", $work, $reporter, $git, '', '', '', $phpstan);

        ob_start();
        $builder->build(new ProjectConfig('Demo', '', ['lint' => ['phpstan' => false]]));
        ob_end_clean();

        self::assertSame([], $reporter->warnings());
    }

    public function testResolvesDependAndSoftdependFromSiblingWorkspaceProjects(): void
    {
        $pmmp = $this->fixture() . '/PocketMine-MP.phar';
        $this->mockPocketMinePhar($pmmp);

        $root = $this->fixture([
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
        $work = $this->fixture();
        $reporter = new Reporter();
        $git = new Git();
        $phpstan = new PhpStan(new PmmpResolver($git, $reporter, $work), $reporter, $root, $work, '5', '', $pmmp);
        $builder = new Builder($root, "$root/build", $work, $reporter, $git, '', '', '', $phpstan, null, [], [$coreProject, $addonProject]);

        ob_start();
        $built = $builder->build($addonProject);
        ob_end_clean();

        self::assertSame([], $reporter->warnings());
        self::assertFileExists((string) $built['path']);
    }

    public function testResolvesDependAndSoftdependViaExtraDepsPharAndLintPhpstanDepsGitHubRepo(): void
    {
        $pmmp = $this->fixture() . '/PocketMine-MP.phar';
        $this->mockPocketMinePhar($pmmp);

        $remote = $this->fixture();
        $this->gitRepository($remote, 'o/depgit', [
            'plugin.yml' => "name: DepGit\nversion: 1.0.0\nmain: depgit\\Api\napi: 5.0.0\n",
            'src/depgit/Api.php' => "<?php\nnamespace depgit;\nclass Api { public function tag(): string { return 'git'; } }\n",
        ]);

        $root = $this->fixture([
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
        \Newlandpe\PharAction\Phar\PharWriter::write("$root/DepPhar.phar", [
            'plugin.yml' => "name: DepPhar\nversion: 1.0.0\nmain: depphar\\Service\napi: 5.0.0\n",
            'src/depphar/Service.php' => "<?php\nnamespace depphar;\nclass Service { public function name(): string { return 'phar'; } }\n",
        ], ['name' => 'DepPhar'], '<?php __HALT_COMPILER();', false);

        $work = $this->fixture();
        $reporter = new Reporter();
        $git = new Git("file://$remote");
        $phpstan = new PhpStan(new PmmpResolver($git, $reporter, $work), $reporter, $root, $work, '5', '', $pmmp);
        $pluginDeps = new PluginDepResolver($git, $reporter, $root, $work);
        $builder = new Builder($root, "$root/build", $work, $reporter, $git, '', '', '', $phpstan, $pluginDeps, ["$root/DepPhar.phar"]);

        ob_start();
        $built = $builder->build(new ProjectConfig('Demo', '', [
            'lint' => ['phpstanDeps' => ['o/depgit']],
        ]));
        ob_end_clean();

        self::assertSame([], $reporter->warnings());
        self::assertFileExists((string) $built['path']);
    }

    public function testPhpstanFailOnErrorTracksErrorsIndependentlyOfLinterWarnings(): void
    {
        $pmmp = $this->fixture() . '/PocketMine-MP.phar';
        $this->mockPocketMinePhar($pmmp);

        // Case 1: clean PHPStan types, but closing PHP tag triggers Linter warning only.
        $rootClean = $this->fixture([
            'plugin.yml' => "name: Clean\nversion: 1.0.0\nmain: clean\\Main\napi: 5.0.0\n",
            'src/clean/Main.php' => "<?php\ndeclare(strict_types=1);\nnamespace clean;\nuse pocketmine\\plugin\\PluginBase;\nfinal class Main extends PluginBase {}\n?>\n",
        ]);
        $work1 = $this->fixture();
        $rep1 = new Reporter();
        $git1 = new Git();
        $stan1 = new PhpStan(new PmmpResolver($git1, $rep1, $work1), $rep1, $rootClean, $work1, '5', '', $pmmp, null, null, 600, true);
        ob_start();
        (new Builder($rootClean, "$rootClean/build", $work1, $rep1, $git1, '', '', '', $stan1))->build(new ProjectConfig('Clean', ''));
        ob_end_clean();
        self::assertCount(1, $rep1->warnings());
        self::assertSame([], $rep1->findings('phpstan'));

        // Case 2: undefined method triggers PHPStan error finding without polluting warnings.
        $rootBad = $this->fixture([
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
        $work2 = $this->fixture();
        $rep2 = new Reporter();
        $git2 = new Git();
        $stan2 = new PhpStan(new PmmpResolver($git2, $rep2, $work2), $rep2, $rootBad, $work2, '5', '', $pmmp, null, null, 600, true);
        ob_start();
        $builtBad = (new Builder($rootBad, "$rootBad/build", $work2, $rep2, $git2, '', '', '', $stan2))->build(new ProjectConfig('Bad', ''));
        ob_end_clean();
        self::assertSame([], $rep2->warnings());
        self::assertCount(1, $rep2->findings('phpstan'));
        self::assertSame('error', $rep2->findings('phpstan')[0]['severity']);
        self::assertSame(['enabled' => true, 'pmmp' => 'PocketMine-MP.phar', 'issues' => 1], $builtBad['phpstan']);
        self::assertSame($rep2->findings('phpstan'), $builtBad['findings']);
    }
}
