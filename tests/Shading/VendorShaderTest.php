<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Tests\Shading;

use ChernegaSergiy\PharAction\Builder;
use ChernegaSergiy\PharAction\Config\ProjectConfig;
use ChernegaSergiy\PharAction\Reporting\Reporter;
use ChernegaSergiy\PharAction\Support\Git;
use ChernegaSergiy\PharAction\Tests\TestCase;

final class VendorShaderTest extends TestCase
{
    public function testTwoPluginsCanLoadDifferentVersionsOfOnePackage(): void
    {
        $build = function (string $plugin, string $version): string {
            $root = $this->fixture([
                'lib/composer.json' => (string) json_encode([
                    'name' => 't/lib',
                    'version' => $version,
                    'require' => ['ext-acme' => '*'],
                    'autoload' => ['psr-4' => ['Acme\\' => 'src/'], 'files' => ['fn.php']],
                ]),
                'lib/src/Version.php' => "<?php namespace Acme; class Version { const V = '$version'; static function flag() { return FLAG; } }",
                'lib/fn.php' => '<?php namespace Acme; function version() { return Version::V; }',
                'p/composer.json' => (string) json_encode([
                    'require' => ['t/lib' => '*'],
                    'repositories' => [['packagist.org' => false], ['type' => 'path', 'url' => '../lib', 'options' => ['symlink' => false]]],
                ]),
                'p/plugin.yml' => "name: $plugin\nversion: 1\nmain: $plugin\\Main\napi: 5.0.0\n",
                "p/src/$plugin/Main.php" => "<?php namespace $plugin; use Acme\\Version; class Main { "
                    . "static function run() { return [Version::V, \\Acme\\version(), Version::flag()]; } }",
            ]);
            $builder = new Builder($root, "$root/build", $this->fixture(), new Reporter(), new Git());
            ob_start();
            $built = $builder->build(new ProjectConfig($plugin, 'p', ['shadeVendor' => true]));
            ob_end_clean();
            return (string) $built['path'];
        };

        $first = $build('one', '1.0.0');
        $second = $build('two', '2.0.0');

        // Stands in for a constant that an extension defines in the package's namespace.
        $script = 'namespace Acme { const FLAG = "ext"; } namespace {'
            . 'foreach (array_slice($argv, 1) as $phar) { require "phar://$phar/vendor/autoload.php"; }'
            . 'foreach (["one", "two"] as $i => $p) { require "phar://{$argv[$i + 1]}/src/$p/Main.php"; echo implode(",", ("$p\\\\Main")::run()), ";"; }'
            . '}';
        $code = $this->fixture(['run.php' => "<?php $script"]);
        $result = shell_exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, "$code/run.php", $first, $second])));

        self::assertSame('1.0.0,1.0.0,ext;2.0.0,2.0.0,ext;', $result);
    }
}
