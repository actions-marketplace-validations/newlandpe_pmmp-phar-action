<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Tests\Phar;

use ChernegaSergiy\PharAction\Phar\PharWriter;
use ChernegaSergiy\PharAction\Tests\TestCase;

final class PharWriterTest extends TestCase
{
    public function testWritesCompressedPharWithSortedEntriesMetadataAndSha256Signature(): void
    {
        $root = $this->fixture();
        $output = "$root/nested/dir/App.phar";

        PharWriter::write(
            $output,
            ['z.txt' => 'last', 'a.txt' => 'first'],
            ['name' => 'App', 'version' => '1.0.0'],
            "<?php\n// custom stub\n__HALT_COMPILER();",
            true
        );

        self::assertFileExists($output);

        $phar = new \Phar($output);
        $entries = [];
        foreach (new \RecursiveIteratorIterator($phar) as $file) {
            $entries[] = str_replace("phar://$output/", '', $file->getPathname());
        }

        self::assertSame(['a.txt', 'z.txt'], $entries);
        self::assertSame('first', $phar['a.txt']->getContent());
        self::assertSame('last', $phar['z.txt']->getContent());
        self::assertSame(['name' => 'App', 'version' => '1.0.0'], $phar->getMetadata());
        self::assertSame('SHA-256', $phar->getSignature()['hash_type'] ?? null);
        self::assertStringContainsString('custom stub', $phar->getStub());
        self::assertTrue($phar['a.txt']->isCompressed(\Phar::GZ));
    }

    public function testWritesUncompressedPharWhenCompressionIsDisabled(): void
    {
        $root = $this->fixture();
        $output = "$root/Plain.phar";

        PharWriter::write($output, ['file.txt' => 'plain body'], [], '<?php __HALT_COMPILER();', false);

        $phar = new \Phar($output);
        self::assertFalse($phar['file.txt']->isCompressed());
        self::assertSame('plain body', $phar['file.txt']->getContent());
    }

    public function testWrapsArchiveInGzipWhenGzipLevelIsPositive(): void
    {
        $root = $this->fixture();
        $output = "$root/Gzipped.phar.gz";

        PharWriter::write($output, ['hello.txt' => 'world'], ['name' => 'Gzipped'], '<?php __HALT_COMPILER();', false, 6);

        $raw = (string) file_get_contents($output);
        self::assertStringStartsWith("\x1f\x8b", $raw);

        $decoded = gzdecode($raw);
        self::assertIsString($decoded);
        self::assertStringContainsString('__HALT_COMPILER', $decoded);
    }

    public function testThrowsWhenPharReadonlyIsEnabled(): void
    {
        $root = $this->fixture();
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $target = var_export("$root/Blocked.phar", true);

        $script = sprintf(
            'require %s; try { ChernegaSergiy\PharAction\Phar\PharWriter::write(%s, ["a.txt" => "1"], []); exit(1); } catch (ChernegaSergiy\PharAction\BuildException $e) { echo $e->getMessage(); exit(0); }',
            $autoload,
            $target
        );

        $process = proc_open(
            [PHP_BINARY, '-d', 'phar.readonly=1', '-r', $script],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        self::assertSame(0, $exit, $stderr);
        self::assertStringContainsString('phar.readonly is enabled', $stdout);
    }
}
