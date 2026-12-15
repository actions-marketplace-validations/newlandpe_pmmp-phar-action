<?php

declare(strict_types=1);

use PharAction\BuildException;
use PharAction\Git;
use PharAction\PharWriter;
use PharAction\PhpStan;
use PharAction\PluginDepResolver;
use PharAction\PmmpResolver;
use PharAction\Reporter;

function mockPocketMinePhar(string $path): void
{
    PharWriter::write($path, [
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
        'src/scheduler/AsyncTask.php' => "<?php\nnamespace pocketmine\\scheduler;\nabstract class AsyncTask extends \\pmmp\\thread\\ThreadSafe { abstract public function onRun(): void; }\n",
    ], ['name' => 'PocketMine-MP'], '<?php __HALT_COMPILER();', false);
}

test('PHPStan analyses plugin against PocketMine-MP, stubs, virions and vendor', function (): void {
    $pmmp = fixture([]) . '/PocketMine-MP.phar';
    mockPocketMinePhar($pmmp);

    $root = fixture([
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
        new PmmpResolver(new Git(), $reporter, fixture([])),
        $reporter,
        $root,
        fixture([]),
        '5',
        '',
        $pmmp
    );
    $phpstan->analyse($root, ['5.0.0'], ["$root/virion/src"], "$root/vendor/autoload.php");
    same([], $reporter->warnings());
});

test('PHPStan reports undefined method calls as warnings with repo-relative paths', function (): void {
    $pmmp = fixture([]) . '/PocketMine-MP.phar';
    mockPocketMinePhar($pmmp);

    $root = fixture([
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
        new PmmpResolver(new Git(), $reporter, fixture([])),
        $reporter,
        $root,
        fixture([]),
        '5',
        '',
        $pmmp
    );

    ob_start();
    $phpstan->analyse($root, ['5.0.0']);
    $output = (string) ob_get_clean();

    same(1, count($reporter->warnings()));
    same(true, str_contains($output, 'file=src/demo/Main.php,line=7::'));
    same(true, str_contains($reporter->warnings()[0], 'nonExistent'));
});

test('project phpstan.neon overrides default level and applies ignoreErrors', function (): void {
    $pmmp = fixture([]) . '/PocketMine-MP.phar';
    mockPocketMinePhar($pmmp);

    $root = fixture([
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
        new PmmpResolver(new Git(), $reporter, fixture([])),
        $reporter,
        $root,
        fixture([]),
        '1',
        '',
        $pmmp
    );

    ob_start();
    $phpstan->analyse($root, ['5.0.0']);
    ob_end_clean();

    // Level 8 flags string|null passed to Logger::info(string), while ignoredCall() is suppressed.
    same(1, count($reporter->warnings()));
    same(true, str_contains($reporter->warnings()[0], 'string|null'));
});

test('PHPStan analyses plugin with extracted dependency PHAR and extra bootstrap files', function (): void {
    $pmmp = fixture([]) . '/PocketMine-MP.phar';
    mockPocketMinePhar($pmmp);

    $root = fixture([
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

    $work = fixture([]);
    $reporter = new Reporter();
    $git = new Git();
    $depResolver = new PluginDepResolver($git, $reporter, $root, $work);
    $deps = $depResolver->resolve(["$root/EconomyAPI.phar"], $root, ['5.0.0']);

    $phpstan = new PhpStan(new PmmpResolver($git, $reporter, $work), $reporter, $root, $work, '5', '', $pmmp);
    $phpstan->analyse($root, ['5.0.0'], $deps['scanDirectories'], null, $deps['bootstrapFiles']);

    same([], $reporter->warnings());
});

test('PHPStan terminates process and throws BuildException when timeout is exceeded', function (): void {
    $pmmp = fixture([]) . '/PocketMine-MP.phar';
    mockPocketMinePhar($pmmp);

    $root = fixture([
        'src/demo/Main.php' => "<?php\nnamespace demo;\nclass Main {}\n",
        'slow-phpstan.php' => "<?php\nsleep(5);\n",
    ]);

    $work = fixture([]);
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
    $message = '';
    try {
        $phpstan->analyse($root, ['5.0.0']);
    } catch (BuildException $e) {
        $message = $e->getMessage();
    }
    $elapsed = microtime(true) - $started;

    same(true, str_contains($message, 'timed out'));
    same(true, $elapsed < 3.0);
});

test('PHPStan records categorized error findings when failOnError is enabled', function (): void {
    $pmmp = fixture([]) . '/PocketMine-MP.phar';
    mockPocketMinePhar($pmmp);

    $root = fixture([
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
        new PmmpResolver(new Git(), $reporter, fixture([])),
        $reporter,
        $root,
        fixture([]),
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

    same(1, $count);
    same([], $reporter->warnings());
    $findings = $reporter->findings('phpstan');
    same(1, count($findings));
    same('error', $findings[0]['severity']);
    same('src/demo/Main.php', $findings[0]['file']);
    same(7, $findings[0]['line']);
    same(true, str_contains($output, '::error file=src/demo/Main.php,line=7::'));
});
