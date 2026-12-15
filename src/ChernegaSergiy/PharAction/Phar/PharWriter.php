<?php

declare(strict_types=1);

namespace ChernegaSergiy\PharAction\Phar;

use ChernegaSergiy\PharAction\BuildException;

final class PharWriter
{
    /**
     * @param array<string, string> $files    PHAR name => contents
     * @param array<string, mixed>  $metadata
     */
    public static function write(
        string $output,
        array $files,
        array $metadata,
        string $stub = '<?php __HALT_COMPILER();',
        bool $compress = true,
        int $gzipLevel = 0
    ): void {
        if ((bool) ini_get('phar.readonly')) {
            throw new BuildException('phar.readonly is enabled; run with php -d phar.readonly=0');
        }
        if (!is_dir(dirname($output)) && !mkdir(dirname($output), 0777, true)) {
            throw new BuildException('Cannot create the output directory');
        }
        // Phar caches archives by path, so each build gets a fresh temporary name.
        $temporary = dirname($output) . '/.' . bin2hex(random_bytes(6)) . '.phar';
        $phar = new \Phar($temporary);
        $phar->startBuffering();
        $phar->setSignatureAlgorithm(\Phar::SHA256);
        $phar->setStub($stub);
        $phar->setMetadata($metadata);
        ksort($files);
        foreach ($files as $name => $contents) {
            $phar->addFromString((string) $name, $contents);
        }
        if ($compress) {
            $phar->compressFiles(\Phar::GZ);
        }
        $phar->stopBuffering();
        unset($phar);

        if ($gzipLevel > 0) {
            file_put_contents($temporary, gzencode((string) file_get_contents($temporary), $gzipLevel));
        }
        rename($temporary, $output);
    }
}
