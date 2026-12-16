<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Tests;

use ChernegaSergiy\PharAction\Phar\PharWriter;
use ChernegaSergiy\PharAction\Support\Paths;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    /** @var list<string> */
    private array $fixtures = [];

    protected function tearDown(): void
    {
        foreach ($this->fixtures as $directory) {
            Paths::remove($directory);
        }
        $this->fixtures = [];
        parent::tearDown();
    }

    /** @param array<string, string> $files */
    protected function fixture(array $files = []): string
    {
        $root = sys_get_temp_dir() . '/pharaction-test-' . bin2hex(random_bytes(6));
        mkdir($root, 0777, true);
        $this->fixtures[] = $root;
        foreach ($files as $name => $content) {
            $path = "$root/$name";
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, $content);
        }
        return $root;
    }

    /**
     * @param array<string, string> $files
     * @param list<string>          $tags
     */
    protected function gitRepository(string $root, string $name, array $files, array $tags = ['1.0.0']): string
    {
        $repoDir = "$root/$name.git";
        foreach ($files as $file => $content) {
            if (!is_dir(dirname("$repoDir/$file"))) {
                mkdir(dirname("$repoDir/$file"), 0777, true);
            }
            file_put_contents("$repoDir/$file", $content);
        }
        $git = 'git -C ' . escapeshellarg($repoDir) . ' -c user.name=t -c user.email=t@t -c commit.gpgsign=false -c tag.gpgsign=false';
        exec("$git init -q && $git add . && $git commit -qm a");
        foreach ($tags as $tag) {
            exec("$git tag " . escapeshellarg($tag));
        }
        return $repoDir;
    }

    protected function mockPocketMinePhar(string $path): void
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
}
