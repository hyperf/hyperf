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

namespace HyperfTest\Di\Aop;

use Hyperf\Di\Aop\LineMapFixer;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
#[CoversNothing]
class LineMapFixerTest extends TestCase
{
    protected function tearDown(): void
    {
        LineMapFixer::clearCache();
    }

    public function testTranslateDoesNotExceedTheOriginalRange(): void
    {
        $translate = new ReflectionMethod(LineMapFixer::class, 'translate');
        $map = [
            'file' => '/app/Test.php',
            'ranges' => [[100, 110, 20, 22]],
        ];

        $this->assertSame(20, $translate->invoke(null, $map, 100));
        $this->assertSame(22, $translate->invoke(null, $map, 105));
        $this->assertNull($translate->invoke(null, $map, 99));
    }

    public function testFormatResolvesInlineProxyLocationWithoutModifyingThrowable(): void
    {
        $directory = sys_get_temp_dir() . '/hyperf-line-map-' . uniqid();
        mkdir($directory);
        $proxyFile = $directory . '/App_LineMapStub.proxy.php';
        $originFile = $directory . '/LineMapStub.php';
        $inlineMap = json_encode([
            'file' => $originFile,
            'ranges' => [[3, 3, 42, 42], [30, 30, 60, 60]],
        ], JSON_UNESCAPED_SLASHES);
        file_put_contents(
            $proxyFile,
            "<?php\n\n\$throw = static function (): void { throw new \\RuntimeException('line map'); };"
            . str_repeat("\n", 27)
            . "\$throw();\n"
            . LineMapFixer::LINE_MAP_PREFIX . $inlineMap . "\n"
        );

        try {
            $this->assertTrue(LineMapFixer::hasInlineLineMap($proxyFile));
            require $proxyFile;
            $this->fail('The proxy fixture must throw an exception.');
        } catch (RuntimeException $exception) {
            $formatted = LineMapFixer::format($exception);

            $this->assertStringContainsString($originFile . ':42', $formatted);
            $this->assertStringContainsString($originFile . '(60)', $formatted);
            $this->assertStringNotContainsString($proxyFile . ':3', $formatted);
            $this->assertStringNotContainsString(':420', $formatted);
            $this->assertSame(realpath($proxyFile), $exception->getFile());
            $this->assertSame(3, $exception->getLine());
            $this->assertSame(
                ['file' => $originFile, 'line' => 42],
                LineMapFixer::resolveLocation($proxyFile, 3)
            );
        } finally {
            @unlink($proxyFile);
            @rmdir($directory);
        }
    }

    public function testFormatTextDoesNotCorruptUnmappedLinesWithPrefixCollision(): void
    {
        $directory = sys_get_temp_dir() . '/hyperf-line-map-prefix-' . uniqid();
        mkdir($directory);
        $proxyFile = $directory . '/App_PrefixStub.proxy.php';
        $originFile = $directory . '/PrefixStub.php';
        $inlineMap = json_encode([
            'file' => $originFile,
            'ranges' => [[3, 3, 42, 42]],
        ], JSON_UNESCAPED_SLASHES);
        file_put_contents(
            $proxyFile,
            "<?php\n\nthrow new \\RuntimeException('see {$proxyFile}:30 and {$proxyFile} on line 30');\n"
            . LineMapFixer::LINE_MAP_PREFIX . $inlineMap . "\n"
        );

        try {
            require $proxyFile;
            $this->fail('The proxy fixture must throw an exception.');
        } catch (RuntimeException $exception) {
            $formatted = LineMapFixer::format($exception);

            $this->assertStringContainsString($originFile . ':42', $formatted);
            $this->assertStringContainsString($proxyFile . ':30', $formatted);
            $this->assertStringContainsString($proxyFile . ' on line 30', $formatted);
            $this->assertStringNotContainsString(':420', $formatted);
            $this->assertStringNotContainsString('on line 420', $formatted);
        } finally {
            @unlink($proxyFile);
            @rmdir($directory);
        }
    }

    public function testFormatTextRespectsPathLeftBoundary(): void
    {
        $directory = sys_get_temp_dir() . '/hyperf-line-map-left-' . uniqid();
        mkdir($directory);
        $proxyFile = $directory . '/App_LeftStub.proxy.php';
        $originFile = $directory . '/LeftStub.php';
        $inlineMap = json_encode([
            'file' => $originFile,
            'ranges' => [[3, 3, 42, 42]],
        ], JSON_UNESCAPED_SLASHES);
        $otherPath = '/var/www' . $proxyFile;
        file_put_contents(
            $proxyFile,
            "<?php\n\nthrow new \\RuntimeException('other {$otherPath}:3');\n"
            . LineMapFixer::LINE_MAP_PREFIX . $inlineMap . "\n"
        );

        try {
            require $proxyFile;
            $this->fail('The proxy fixture must throw an exception.');
        } catch (RuntimeException $exception) {
            $formatted = LineMapFixer::format($exception);

            $this->assertStringContainsString('other ' . $otherPath . ':3', $formatted);
            $this->assertStringContainsString('in ' . $originFile . ':42', $formatted);
            $this->assertStringNotContainsString('/var/www' . $originFile, $formatted);
        } finally {
            @unlink($proxyFile);
            @rmdir($directory);
        }
    }
}
