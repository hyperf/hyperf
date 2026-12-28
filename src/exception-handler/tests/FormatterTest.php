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

namespace HyperfTest\ExceptionHandler;

use Hyperf\Di\Aop\LineMapFixer;
use Hyperf\ExceptionHandler\Formatter\DefaultFormatter;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
#[CoversNothing]
class FormatterTest extends TestCase
{
    public function testDefaultFormatter()
    {
        $formatter = new DefaultFormatter();

        $message = uniqid();
        $code = rand(1000, 9999);
        $exception = new RuntimeException($message, $code);
        $this->assertSame((string) $exception, $formatter->format($exception));
    }

    public function testDefaultFormatterResolvesInlineProxyLineMap(): void
    {
        $directory = sys_get_temp_dir() . '/hyperf-formatter-line-map-' . uniqid();
        mkdir($directory);
        $proxyFile = $directory . '/App_FormatterStub.proxy.php';
        $originFile = $directory . '/FormatterStub.php';
        $inlineMap = json_encode([
            'file' => $originFile,
            'ranges' => [[3, 3, 28, 28]],
        ], JSON_UNESCAPED_SLASHES);
        file_put_contents(
            $proxyFile,
            "<?php\n\nthrow new \\RuntimeException('formatter line map');\n"
            . LineMapFixer::LINE_MAP_PREFIX . $inlineMap . "\n"
        );

        try {
            require $proxyFile;
            $this->fail('The proxy fixture must throw an exception.');
        } catch (RuntimeException $exception) {
            $formatter = new DefaultFormatter();
            $formatted = $formatter->format($exception);

            $this->assertStringContainsString($originFile . ':28', $formatted);
            $this->assertStringNotContainsString($proxyFile . ':3', $formatted);
            $this->assertSame(realpath($proxyFile), $exception->getFile());
            $this->assertSame(3, $exception->getLine());
        } finally {
            LineMapFixer::clearCache();
            @unlink($proxyFile);
            @rmdir($directory);
        }
    }
}
