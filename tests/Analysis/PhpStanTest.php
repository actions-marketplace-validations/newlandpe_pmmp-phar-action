<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Tests\Analysis;

use ChernegaSergiy\PharAction\Analysis\PhpStan;
use ChernegaSergiy\PharAction\Analysis\PluginDepResolver;
use ChernegaSergiy\PharAction\Analysis\PmmpResolver;
use ChernegaSergiy\PharAction\BuildException;
use ChernegaSergiy\PharAction\Phar\PharWriter;
use ChernegaSergiy\PharAction\Reporting\Reporter;
use ChernegaSergiy\PharAction\Support\Git;
use ChernegaSergiy\PharAction\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class PhpStanTest extends TestCase
{
    public function testAnalysesPluginAgainstPocketMineMpStubsVirionsAndVendor(): void
    {
        $pmmp = $this->fixture() . '/PocketMine-MP.phar';
        $this->mockPocketMinePhar($pmmp);

        $root = $this->fixture([
            'src/demo/Main.php' => <<<'PHP'
                <?php
                declare(strict_types=1);
                namespace demo;
                use pocketmine\plugin\PluginBase;
                use pocketmine\scheduler\AsyncTask;
                use v\Lib\Helper;
                use VendorPkg\Client;
                class Task extends AsyncTask {
                    public function onRun(): void {}
                }
                class Main extends PluginBase {
                    public function test(Helper $helper, Client $client): void {
                        $this->getLogger()->info($helper->greet() . $client->ping());
                        (new Task())->onRun();
                    }
                }
                PHP,
            'virion/src/v/Lib/Helper.php' => "<?php\nnamespace v\\Lib;\nclass Helper { public function greet(): string { return 'hi'; } }\n",
            'vendor/autoload.php' => "<?php\nrequire_once __DIR__ . '/Client.php';\n",
            'vendor/Client.php' => "<?php\nnamespace VendorPkg;\nclass Client { public function ping(): string { return 'pong'; } }\n",
        ]);

        $reporter = new Reporter();
        $phpstan = new PhpStan(
            new PmmpResolver(new Git(), $reporter, $this->fixture()),
            $reporter,
            $root,
            $this->fixture(),
            '5',
            '',
            $pmmp
        );
        ob_start();
        $phpstan->analyse($root, ['5.0.0'], ["$root/virion/src"], "$root/vendor/autoload.php");
        ob_end_clean();

        self::assertSame([], $reporter->warnings());
    }

    public function testReportsUndefinedMethodCallsAsWarningsWithRepoRelativePaths(): void
    {
        $pmmp = $this->fixture() . '/PocketMine-MP.phar';
        $this->mockPocketMinePhar($pmmp);

        $root = $this->fixture([
            'src/demo/Main.php' => <<<'PHP'
                <?php
                declare(strict_types=1);
                namespace demo;
                use pocketmine\plugin\PluginBase;
                class Main extends PluginBase {
                    public function onEnable(): void {
                        $this->getLogger()->nonExistent();
                    }
                }
                PHP,
        ]);

        $reporter = new Reporter();
        $phpstan = new PhpStan(
            new PmmpResolver(new Git(), $reporter, $this->fixture()),
            $reporter,
            $root,
            $this->fixture(),
            '5',
            '',
            $pmmp
        );

        ob_start();
        $phpstan->analyse($root, ['5.0.0']);
        $output = (string) ob_get_clean();

        self::assertCount(1, $reporter->warnings());
        self::assertStringContainsString('file=src/demo/Main.php,line=7::', $output);
        self::assertStringContainsString('nonExistent', $reporter->warnings()[0]);
    }

    public function testProjectPhpstanNeonOverridesDefaultLevelAndAppliesIgnoreErrors(): void
    {
        $pmmp = $this->fixture() . '/PocketMine-MP.phar';
        $this->mockPocketMinePhar($pmmp);

        $root = $this->fixture([
            'phpstan.neon' => <<<'NEON'
                parameters:
                    level: 8
                    ignoreErrors:
                        - '#Call to an undefined method pocketmine\\plugin\\Logger::ignoredCall\(\)#'
                NEON,
            'src/demo/Main.php' => <<<'PHP'
                <?php
                declare(strict_types=1);
                namespace demo;
                use pocketmine\plugin\PluginBase;
                class Main extends PluginBase {
                    public function test(?string $name): void {
                        $this->getLogger()->ignoredCall();
                        $this->getLogger()->info($name);
                    }
                }
                PHP,
        ]);

        $reporter = new Reporter();
        $phpstan = new PhpStan(
            new PmmpResolver(new Git(), $reporter, $this->fixture()),
            $reporter,
            $root,
            $this->fixture(),
            '1',
            '',
            $pmmp
        );

        ob_start();
        $phpstan->analyse($root, ['5.0.0']);
        ob_end_clean();

        // Level 8 flags string|null passed to Logger::info(string), while ignoredCall() is suppressed.
        self::assertCount(1, $reporter->warnings());
        self::assertStringContainsString('string|null', $reporter->warnings()[0]);
    }

    public function testAnalysesPluginWithExtractedDependencyPharAndExtraBootstrapFiles(): void
    {
        $pmmp = $this->fixture() . '/PocketMine-MP.phar';
        $this->mockPocketMinePhar($pmmp);

        $root = $this->fixture([
            'plugin.yml' => "name: Consumer\nversion: 1.0.0\nmain: consumer\\Main\napi: 5.0.0\ndepend: [EconomyAPI]\n",
            'src/consumer/Main.php' => <<<'PHP'
                <?php
                declare(strict_types=1);
                namespace consumer;
                use dep\EconomyAPI;
                use pocketmine\plugin\PluginBase;
                class Main extends PluginBase {
                    public function check(EconomyAPI $api): void {
                        $this->getLogger()->info($api->balance()->format());
                    }
                }
                PHP,
        ]);

        PharWriter::write("$root/EconomyAPI.phar", [
            'plugin.yml' => "name: EconomyAPI\nversion: 1.0.0\nmain: dep\\EconomyAPI\napi: 5.0.0\n",
            'src/dep/EconomyAPI.php' => <<<'PHP'
                <?php
                declare(strict_types=1);
                namespace dep;
                use EcoVendor\Money;
                class EconomyAPI {
                    public function balance(): Money { return new Money(); }
                }
                PHP,
            'vendor/autoload.php' => "<?php\nrequire_once __DIR__ . '/Money.php';\n",
            'vendor/Money.php' => "<?php\nnamespace EcoVendor;\nclass Money { public function format(): string { return '100'; } }\n",
        ], ['name' => 'EconomyAPI'], '<?php __HALT_COMPILER();', false);

        $work = $this->fixture();
        $reporter = new Reporter();
        $git = new Git();
        $depResolver = new PluginDepResolver($git, $reporter, $root, $work);
        $deps = $depResolver->resolve(["$root/EconomyAPI.phar"], $root, ['5.0.0']);

        $phpstan = new PhpStan(new PmmpResolver($git, $reporter, $work), $reporter, $root, $work, '5', '', $pmmp);
        ob_start();
        $phpstan->analyse($root, ['5.0.0'], $deps['scanDirectories'], null, $deps['bootstrapFiles']);
        ob_end_clean();

        self::assertSame([], $reporter->warnings());
    }

    public function testTerminatesProcessAndThrowsBuildExceptionWhenTimeoutIsExceeded(): void
    {
        $pmmp = $this->fixture() . '/PocketMine-MP.phar';
        $this->mockPocketMinePhar($pmmp);

        $root = $this->fixture([
            'src/demo/Main.php' => "<?php\nnamespace demo;\nclass Main {}\n",
            'slow-phpstan.php' => "<?php\nsleep(5);\n",
        ]);

        $work = $this->fixture();
        $reporter = new Reporter();
        $phpstan = new PhpStan(
            new PmmpResolver(new Git(), $reporter, $work),
            $reporter,
            $root,
            $work,
            '5',
            '',
            $pmmp,
            "$root/slow-phpstan.php",
            null,
            1
        );

        $started = microtime(true);
        try {
            ob_start();
            try {
                $phpstan->analyse($root, ['5.0.0']);
            } finally {
                ob_end_clean();
            }
            self::fail('Expected timeout BuildException was not thrown');
        } catch (BuildException $e) {
            $elapsed = microtime(true) - $started;
            self::assertStringContainsString('timed out', $e->getMessage());
            self::assertLessThan(3.0, $elapsed);
        }
    }

    public function testRecordsCategorizedErrorFindingsWhenFailOnErrorIsEnabled(): void
    {
        $pmmp = $this->fixture() . '/PocketMine-MP.phar';
        $this->mockPocketMinePhar($pmmp);

        $root = $this->fixture([
            'src/demo/Main.php' => <<<'PHP'
                <?php
                declare(strict_types=1);
                namespace demo;
                use pocketmine\plugin\PluginBase;
                class Main extends PluginBase {
                    public function onEnable(): void {
                        $this->getLogger()->nonExistent();
                    }
                }
                PHP,
        ]);

        $reporter = new Reporter();
        $phpstan = new PhpStan(
            new PmmpResolver(new Git(), $reporter, $this->fixture()),
            $reporter,
            $root,
            $this->fixture(),
            '5',
            '',
            $pmmp,
            null,
            null,
            600,
            true
        );

        ob_start();
        $count = $phpstan->analyse($root, ['5.0.0']);
        $output = (string) ob_get_clean();

        self::assertSame(1, $count);
        self::assertSame([], $reporter->warnings());
        $findings = $reporter->findings('phpstan');
        self::assertCount(1, $findings);
        self::assertSame('error', $findings[0]['severity']);
        self::assertSame('src/demo/Main.php', $findings[0]['file']);
        self::assertSame(7, $findings[0]['line']);
        self::assertStringContainsString('::error file=src/demo/Main.php,line=7::', $output);
    }

    public function testSubprocessDoesNotInheritSecrets(): void
    {
        $pmmp = $this->fixture() . '/PocketMine-MP.phar';
        $this->mockPocketMinePhar($pmmp);

        $captureFile = $this->fixture() . '/env.json';
        $fakePhpStan = $this->fixture([
            'fake-phpstan.php' => sprintf(
                <<<'PHP'
                <?php
                file_put_contents(%s, json_encode([
                    'INPUT_TOKEN' => getenv('INPUT_TOKEN'),
                    'GITHUB_TOKEN' => getenv('GITHUB_TOKEN'),
                    'GH_TOKEN' => getenv('GH_TOKEN'),
                    'COMPOSER_AUTH' => getenv('COMPOSER_AUTH'),
                ]));
                echo json_encode(['totals' => ['file_errors' => 0], 'files' => []]);
                PHP,
                var_export($captureFile, true)
            ),
        ]) . '/fake-phpstan.php';

        $root = $this->fixture([
            'src/demo/Main.php' => "<?php\nnamespace demo;\nclass Main {}\n",
        ]);

        $secrets = [
            'INPUT_TOKEN' => 'secret-input',
            'GITHUB_TOKEN' => 'secret-github',
            'GH_TOKEN' => 'secret-gh',
            'COMPOSER_AUTH' => '{"bearer":{"github.com":"secret"}}',
        ];
        $previous = [];
        foreach ($secrets as $name => $value) {
            $previous[$name] = getenv($name);
            putenv("$name=$value");
        }

        try {
            $reporter = new Reporter();
            $phpstan = new PhpStan(
                new PmmpResolver(new Git(), $reporter, $this->fixture()),
                $reporter,
                $root,
                $this->fixture(),
                '5',
                '',
                $pmmp,
                $fakePhpStan
            );
            ob_start();
            try {
                $phpstan->analyse($root, ['5.0.0']);
            } finally {
                ob_end_clean();
            }
        } finally {
            foreach ($previous as $name => $old) {
                putenv($old === false ? $name : "$name=$old");
            }
        }

        $seen = json_decode((string) file_get_contents($captureFile), true);
        self::assertSame([
            'INPUT_TOKEN' => false,
            'GITHUB_TOKEN' => false,
            'GH_TOKEN' => false,
            'COMPOSER_AUTH' => false,
        ], $seen);
    }

    public function testExtractsPocketMinePharAndScansDirectoriesWithoutBootstrapAutoloaders(): void
    {
        $pmmp = $this->fixture() . '/PocketMine-MP.phar';
        $this->mockPocketMinePhar($pmmp);

        $captureFile = $this->fixture() . '/configs.json';
        $fakePhpStan = $this->fixture([
            'fake-phpstan.php' => sprintf(
                <<<'PHP'
                <?php
                $index = array_search('-c', $argv, true);
                $config = $index !== false ? (string) file_get_contents($argv[$index + 1]) : '';
                $configs = is_file(%1$s) ? json_decode((string) file_get_contents(%1$s), true) : [];
                $configs[] = $config;
                file_put_contents(%1$s, json_encode($configs));
                echo json_encode(['totals' => ['file_errors' => 0], 'files' => []]);
                PHP,
                var_export($captureFile, true)
            ),
        ]) . '/fake-phpstan.php';

        $root = $this->fixture([
            'src/demo/Main.php' => "<?php\nnamespace demo;\nclass Main {}\n",
            'vendor/autoload.php' => "<?php\n",
        ]);
        $work = $this->fixture();

        $reporter = new Reporter();
        $phpstan = new PhpStan(
            new PmmpResolver(new Git(), $reporter, $this->fixture()),
            $reporter,
            $root,
            $work,
            '5',
            '',
            $pmmp,
            $fakePhpStan
        );

        ob_start();
        try {
            $phpstan->analyse($root, ['5.0.0'], [], "$root/vendor/autoload.php");
            $phpstan->analyse($root, ['5.0.0'], [], "$root/vendor/autoload.php");
        } finally {
            ob_end_clean();
        }

        $configs = json_decode((string) file_get_contents($captureFile), true);
        self::assertIsArray($configs);
        self::assertCount(2, $configs);
        self::assertStringNotContainsString('phar://', $configs[0]);
        self::assertStringNotContainsString('bootstrapFiles:', $configs[0]);
        self::assertStringContainsString('scanDirectories:', $configs[0]);
        self::assertSame(1, preg_match("~'([^']+/pmmp-[0-9a-f]{12}/src)'~", $configs[0], $match));
        self::assertDirectoryExists($match[1]);
        self::assertStringContainsString("$root/vendor", $configs[0]);
        self::assertStringContainsString($match[1], $configs[1]);
    }

    public function testIncompatibleReturnTypeWithPluginComposerAutoloadDoesNotCrashPhpStan(): void
    {
        $pmmp = $this->fixture() . '/PocketMine-MP.phar';
        PharWriter::write($pmmp, [
            'vendor/autoload.php' => "<?php\n",
            'src/plugin/Logger.php' => "<?php\nnamespace pocketmine\\plugin;\nclass Logger {}\n",
            'src/network/Handler.php' => "<?php\nnamespace pocketmine\\network;\nuse pocketmine\\plugin\\Logger;\nclass Handler { public function parse(): Logger { return new Logger(); } }\n",
        ], ['name' => 'PocketMine-MP'], '<?php __HALT_COMPILER();', false);

        $root = $this->fixture([
            'src/demo/BadHandler.php' => <<<'PHP'
                <?php
                declare(strict_types=1);
                namespace demo;
                use pocketmine\network\Handler;
                use pocketmine\network\MissingType;
                class BadHandler extends Handler {
                    public function parse(): MissingType {
                        return new MissingType();
                    }
                }
                PHP,
            'vendor/autoload.php' => <<<'PHP'
                <?php
                spl_autoload_register(static function (string $class): void {
                    if (str_starts_with($class, 'demo\\')) {
                        require __DIR__ . '/../src/' . str_replace('\\', '/', $class) . '.php';
                    }
                });
                PHP,
        ]);

        $reporter = new Reporter();
        $phpstan = new PhpStan(new PmmpResolver(new Git(), $reporter, $this->fixture()), $reporter, $root, $this->fixture(), '5', '', $pmmp);

        ob_start();
        try {
            $count = $phpstan->analyse($root, ['5.0.0'], [], "$root/vendor/autoload.php");
        } finally {
            ob_end_clean();
        }

        self::assertGreaterThan(0, $count);
        $findings = $reporter->findings('phpstan');
        self::assertNotEmpty($findings);
        foreach ($findings as $finding) {
            self::assertStringNotContainsString('Child process error', $finding['message']);
            self::assertSame('src/demo/BadHandler.php', $finding['file']);
        }
    }

    public function testIgnoreErrorsNestedPathsDoesNotSuppressDefaultSrcPath(): void
    {
        $pmmp = $this->fixture() . '/PocketMine-MP.phar';
        $this->mockPocketMinePhar($pmmp);

        $root = $this->fixture([
            'phpstan.neon' => <<<'NEON'
                parameters:
                    excludePaths:
                        analyse:
                            - src/demo/Excluded.php
                    ignoreErrors:
                        -
                            identifier: method.notFound
                            message: '#ignoredCall#'
                            paths:
                                - src/demo/Ignored.php
                NEON,
            'src/demo/Ignored.php' => <<<'PHP'
                <?php
                declare(strict_types=1);
                namespace demo;
                use pocketmine\plugin\PluginBase;
                class Ignored extends PluginBase {
                    public function run(): void {
                        $this->getLogger()->ignoredCall();
                    }
                }
                PHP,
            'src/demo/Excluded.php' => <<<'PHP'
                <?php
                declare(strict_types=1);
                namespace demo;
                use pocketmine\plugin\PluginBase;
                class Excluded extends PluginBase {
                    public function run(): void {
                        $this->getLogger()->excludedCall();
                    }
                }
                PHP,
            'src/demo/Checked.php' => <<<'PHP'
                <?php
                declare(strict_types=1);
                namespace demo;
                use pocketmine\plugin\PluginBase;
                class Checked extends PluginBase {
                    public function run(): void {
                        $this->getLogger()->checkedCall();
                    }
                }
                PHP,
        ]);

        $reporter = new Reporter();
        $phpstan = new PhpStan(
            new PmmpResolver(new Git(), $reporter, $this->fixture()),
            $reporter,
            $root,
            $this->fixture(),
            '5',
            '',
            $pmmp
        );

        ob_start();
        try {
            $phpstan->analyse($root, ['5.0.0']);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        $warnings = $reporter->warnings();
        self::assertCount(1, $warnings);
        self::assertStringContainsString('file=src/demo/Checked.php', $output);
        self::assertStringContainsString('checkedCall', $warnings[0]);
    }

    /** @return array<string, array{string}> */
    public static function projectConfigNames(): array
    {
        return [
            'phpstan.neon' => ['phpstan.neon'],
            'phpstan.neon.dist' => ['phpstan.neon.dist'],
            'phpstan.dist.neon' => ['phpstan.dist.neon'],
        ];
    }

    #[DataProvider('projectConfigNames')]
    public function testExplicitTopLevelPathsInProjectConfigAreRespected(string $configName): void
    {
        $this->assertCustomPathsAreRespected([$configName => "parameters:\n\tpaths:\n\t\t- custom\n"]);
    }

    public function testPathsOverrideOperatorInProjectConfigIsRespected(): void
    {
        $this->assertCustomPathsAreRespected(['phpstan.neon' => "parameters:\n\tpaths!:\n\t\t- custom\n"]);
    }

    public function testInlinePathsOverrideOperatorInProjectConfigIsRespected(): void
    {
        $this->assertCustomPathsAreRespected(['phpstan.neon' => "parameters: {paths!: [custom]}\n"]);
    }

    /** @return array<string, array{string}> */
    public static function includedPathsConfigEntries(): array
    {
        return [
            'quoted path with a space' => ["includes:\n\t- 'my config/paths.neon'\n"],
            'double-quoted path with a space' => ["includes:\n\t- \"my config/paths.neon\"\n"],
            'inline list with a space' => ["includes: ['my config/paths.neon']\n"],
        ];
    }

    #[DataProvider('includedPathsConfigEntries')]
    public function testPathsDeclaredInAnIncludedConfigWithASpaceInItsPathAreRespected(string $includes): void
    {
        $this->assertCustomPathsAreRespected([
            'phpstan.neon' => $includes,
            'my config/paths.neon' => "parameters:\n\tpaths:\n\t\t- ../custom\n",
        ]);
    }

    /**
     * Analyses a project whose config files are given; code outside `custom/` is broken and code
     * inside it is fine, so the build only stays clean when the config's own paths are used.
     *
     * @param array<string, string> $configFiles
     */
    private function assertCustomPathsAreRespected(array $configFiles): void
    {
        $pmmp = $this->fixture() . '/PocketMine-MP.phar';
        $this->mockPocketMinePhar($pmmp);

        $root = $this->fixture($configFiles + [
            'src/demo/Outside.php' => <<<'PHP'
                <?php
                declare(strict_types=1);
                namespace demo;
                use pocketmine\plugin\PluginBase;
                class Outside extends PluginBase {
                    public function run(): void {
                        $this->getLogger()->nonExistent();
                    }
                }
                PHP,
            'custom/demo/Inside.php' => <<<'PHP'
                <?php
                declare(strict_types=1);
                namespace demo;
                use pocketmine\plugin\PluginBase;
                class Inside extends PluginBase {
                    public function run(): void {
                        $this->getLogger()->info('ok');
                    }
                }
                PHP,
        ]);

        $reporter = new Reporter();
        $phpstan = new PhpStan(
            new PmmpResolver(new Git(), $reporter, $this->fixture()),
            $reporter,
            $root,
            $this->fixture(),
            '5',
            '',
            $pmmp
        );

        ob_start();
        try {
            $phpstan->analyse($root, ['5.0.0']);
        } finally {
            ob_end_clean();
        }

        self::assertSame([], $reporter->warnings());
    }

    public function testAnalysesReadonlyClassWithRunningPhpVersionInsteadOfActionPlatform(): void
    {
        if (PHP_VERSION_ID < 80200) {
            self::markTestSkipped('Requires PHP 8.2+');
        }

        $pmmp = $this->fixture() . '/PocketMine-MP.phar';
        $this->mockPocketMinePhar($pmmp);

        $root = $this->fixture([
            'src/demo/Payload.php' => <<<'PHP'
                <?php
                declare(strict_types=1);
                namespace demo;
                final readonly class Payload {
                    public function __construct(public string $name) {}
                }
                PHP,
        ]);

        $reporter = new Reporter();
        $phpstan = new PhpStan(
            new PmmpResolver(new Git(), $reporter, $this->fixture()),
            $reporter,
            $root,
            $this->fixture(),
            '5',
            '',
            $pmmp
        );

        ob_start();
        try {
            $phpstan->analyse($root, ['5.0.0']);
        } finally {
            ob_end_clean();
        }

        self::assertSame([], $reporter->warnings());
    }
}
