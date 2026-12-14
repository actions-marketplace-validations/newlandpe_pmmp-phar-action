<?php

declare(strict_types=1);

namespace PharAction;

/** Prints messages as GitHub Actions workflow commands. */
final class Reporter
{
    /** @var list<string> */
    private array $warnings = [];

    public function info(string $message): void
    {
        echo $message, PHP_EOL;
    }

    public function warning(string $message, ?string $file = null, ?int $line = null): void
    {
        $this->warnings[] = $message;
        $props = [];
        if ($file !== null) {
            $props[] = 'file=' . self::escapeProperty($file);
        }
        if ($line !== null) {
            $props[] = 'line=' . $line;
        }
        echo '::warning ', implode(',', $props), '::', self::escape($message), PHP_EOL;
    }

    public function error(string $message): void
    {
        echo '::error::', self::escape($message), PHP_EOL;
    }

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    private static function escape(string $value): string
    {
        return str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $value);
    }

    private static function escapeProperty(string $value): string
    {
        return str_replace([':', ','], ['%3A', '%2C'], self::escape($value));
    }
}
