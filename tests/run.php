<?php

declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

$tests = [];

function test(string $name, Closure $body): void
{
    global $tests;
    $tests[$name] = $body;
}

function same(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException("expected " . var_export($expected, true) . ", got " . var_export($actual, true));
    }
}

/** @param array<string, string> $files */
function fixture(array $files): string
{
    $root = sys_get_temp_dir() . '/pharaction-test-' . bin2hex(random_bytes(6));
    mkdir($root, 0777, true);
    foreach ($files as $name => $content) {
        $path = "$root/$name";
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $content);
    }
    return $root;
}

foreach (glob(__DIR__ . '/*Test.php') as $file) {
    require $file;
}

$failed = 0;
foreach ($tests as $name => $body) {
    ob_start();
    try {
        $body();
        ob_end_clean();
        echo "ok   $name\n";
    } catch (Throwable $e) {
        $output = ob_get_clean();
        $failed++;
        echo "FAIL $name\n     {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})\n$output";
    }
}
echo count($tests) - $failed, '/', count($tests), " passed\n";
exit($failed === 0 ? 0 : 1);
