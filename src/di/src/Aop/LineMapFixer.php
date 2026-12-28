<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */

namespace Hyperf\Di\Aop;

use Throwable;

/**
 * Resolve proxy locations to their original source locations using the inline
 * line map comment embedded at the end of generated `.proxy.php` files, without
 * modifying the Throwable object or its engine-managed trace.
 */
class LineMapFixer
{
    public const LINE_MAP_PREFIX = '// @hyperf-line-map ';

    /**
     * Loaded line maps keyed by resolved proxy file path.
     *
     * @var array<string, ?array{file: string, ranges: array<int, array{int, int, int, int}>}>
     */
    private static array $mapsByFile = [];

    /**
     * Format an exception with proxy locations translated to source locations.
     */
    public static function format(Throwable $exception): string
    {
        return self::formatText($exception, (string) $exception);
    }

    /**
     * Translate proxy locations in already-rendered exception output.
     */
    public static function formatText(Throwable $exception, string $text): string
    {
        $locations = [];
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            self::collectLocation($current->getFile(), $current->getLine(), $locations);
            foreach ($current->getTrace() as $frame) {
                if (isset($frame['file'], $frame['line'])) {
                    self::collectLocation($frame['file'], $frame['line'], $locations);
                }
            }
        }

        if ($locations === []) {
            return $text;
        }

        $quotedFiles = array_map(
            static fn (string $file): string => preg_quote($file, '/'),
            array_keys($locations)
        );
        usort($quotedFiles, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        $pattern = '/(?<![\w\/\\\.-])(' . implode('|', $quotedFiles) . ')(?::(\d+)(?!\d)|\((\d+)\)| on line (\d+)(?!\d))/';

        return preg_replace_callback($pattern, static function (array $matches) use ($locations): string {
            $file = $matches[1];
            if ($matches[2] !== '') {
                $line = (int) $matches[2];
                $format = '%s:%d';
            } elseif ($matches[3] !== '') {
                $line = (int) $matches[3];
                $format = '%s(%d)';
            } else {
                $line = (int) $matches[4];
                $format = '%s on line %d';
            }

            $target = $locations[$file][$line] ?? null;
            if ($target === null) {
                return $matches[0];
            }

            return sprintf($format, $target['file'], $target['line']);
        }, $text) ?? $text;
    }

    /**
     * Resolve one proxy file location. Unmapped locations are returned unchanged.
     *
     * @return array{file: string, line: int}
     */
    public static function resolveLocation(string $file, int $line): array
    {
        if (! self::isProxyFile($file)) {
            return ['file' => $file, 'line' => $line];
        }

        $map = self::loadMap($file);
        $originLine = $map === null ? null : self::translate($map, $line);
        if ($originLine === null) {
            return ['file' => $file, 'line' => $line];
        }

        return ['file' => $map['file'], 'line' => $originLine];
    }

    /**
     * Whether the proxy file contains an inline line map trailing comment.
     */
    public static function hasInlineLineMap(string $proxyFile): bool
    {
        $lastLine = self::readLastLine($proxyFile);
        return $lastLine !== null && str_starts_with($lastLine, self::LINE_MAP_PREFIX);
    }

    /**
     * Clear the in-memory line map cache.
     */
    public static function clearCache(): void
    {
        self::$mapsByFile = [];
    }

    /**
     * @param array<string, array<int, array{file: string, line: int}>> $locations
     */
    private static function collectLocation(string $file, int $line, array &$locations): void
    {
        if (isset($locations[$file][$line])) {
            return;
        }
        $location = self::resolveLocation($file, $line);
        if ($location['file'] === $file && $location['line'] === $line) {
            return;
        }
        $locations[$file][$line] = $location;
    }

    /**
     * Load and cache the inline line map from the tail of a `.proxy.php` file.
     *
     * @return ?array{file: string, ranges: array<int, array{int, int, int, int}>}
     */
    private static function loadMap(string $proxyFile): ?array
    {
        $key = realpath($proxyFile) ?: $proxyFile;
        if (array_key_exists($key, self::$mapsByFile)) {
            return self::$mapsByFile[$key];
        }
        if (! is_file($key)) {
            return null;
        }

        $lastLine = self::readLastLine($key);
        if ($lastLine === null || ! str_starts_with($lastLine, self::LINE_MAP_PREFIX)) {
            return self::$mapsByFile[$key] = null;
        }

        $payload = substr($lastLine, strlen(self::LINE_MAP_PREFIX));
        $data = json_decode($payload, true);
        if (! is_array($data) || ! is_string($data['file'] ?? null) || ! is_array($data['ranges'] ?? null)) {
            return self::$mapsByFile[$key] = null;
        }

        return self::$mapsByFile[$key] = [
            'file' => $data['file'],
            'ranges' => $data['ranges'],
        ];
    }

    private static function readLastLine(string $file): ?string
    {
        if (! is_file($file)) {
            return null;
        }
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return null;
        }
        try {
            if (fseek($handle, 0, SEEK_END) !== 0) {
                return null;
            }
            $pos = ftell($handle);
            if ($pos === false || $pos === 0) {
                return null;
            }

            $buffer = '';
            $chunkSize = 4096;
            while ($pos > 0) {
                $read = min($chunkSize, $pos);
                $pos -= $read;
                if (fseek($handle, $pos, SEEK_SET) !== 0) {
                    return null;
                }
                $chunk = fread($handle, $read);
                if ($chunk === false) {
                    return null;
                }
                $buffer = $chunk . $buffer;
                $trimmed = rtrim($buffer, "\r\n");
                if ($trimmed === '') {
                    continue;
                }
                $newlinePos = strrpos($trimmed, "\n");
                if ($newlinePos !== false) {
                    return substr($trimmed, $newlinePos + 1);
                }
            }

            $trimmed = rtrim($buffer, "\r\n");
            return $trimmed === '' ? null : $trimmed;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Translate a proxy line number to the original source line number using
     * the narrowest matched range.
     *
     * @param array{file: string, ranges: array<int, array{int, int, int, int}>} $map
     */
    private static function translate(array $map, int $line): ?int
    {
        $best = null;
        foreach ($map['ranges'] as $range) {
            [$proxyStart, $proxyEnd] = $range;
            if ($line < $proxyStart || $line > $proxyEnd) {
                continue;
            }
            if ($best === null || ($proxyEnd - $proxyStart) <= ($best[1] - $best[0])) {
                $best = $range;
            }
        }
        if ($best === null) {
            return null;
        }
        return min($best[3], $best[2] + ($line - $best[0]));
    }

    private static function isProxyFile(string $file): bool
    {
        return str_ends_with($file, '.proxy.php');
    }
}
