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

use Hyperf\Di\Annotation\AspectCollector;
use Hyperf\Di\Aop\Ast;
use Hyperf\Di\Aop\LineMapFixer;
use Hyperf\Di\Aop\LineMapPrinter;
use Hyperf\Di\ReflectionManager;
use HyperfTest\Di\Stub\Ast\BarAspect;
use HyperfTest\Di\Stub\ThrowingStub;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * @internal
 * @coversNothing
 */
#[CoversNothing]
class LineMapPrinterTest extends TestCase
{
    protected function tearDown(): void
    {
        AspectCollector::clear();
        ReflectionManager::clear();
        LineMapFixer::clearCache();
    }

    public function testProxyWithLineMapMatchesStandardOutputAndMapsComplexStatements(): void
    {
        AspectCollector::setAround(BarAspect::class, [ThrowingStub::class], []);

        $ast = new Ast();
        $standardCode = $ast->proxy(ThrowingStub::class);
        $result = $ast->proxyWithLineMap(ThrowingStub::class);

        $this->assertSame($standardCode, $result['code']);
        $originFile = realpath((new ReflectionClass(ThrowingStub::class))->getFileName());
        $this->assertSame($originFile, $result['map']['file']);

        $directory = sys_get_temp_dir() . '/hyperf-line-map-printer-' . uniqid();
        mkdir($directory);
        $proxyFile = $directory . '/ThrowingStub.proxy.php';
        file_put_contents(
            $proxyFile,
            $result['code'] . "\n" . LineMapFixer::LINE_MAP_PREFIX . json_encode($result['map'], JSON_UNESCAPED_SLASHES) . "\n"
        );

        try {
            $originLines = file($originFile);
            $proxyLines = explode("\n", $result['code']);

            // 1. Method signature line (for TypeError / ArgumentCountError)
            $originSigLine = $this->findLine($originLines, 'public function fail(int $code = 0): void');
            $proxySigLine = $this->findLine($proxyLines, 'public function fail(int $code = 0): void');
            $this->assertSame(
                ['file' => $originFile, 'line' => $originSigLine],
                LineMapFixer::resolveLocation($proxyFile, $proxySigLine)
            );

            // 2. Direct throw inside AOP-rewritten method
            $originThrowLine = $this->findLine($originLines, "throw new RuntimeException('line map'");
            $proxyThrowLine = $this->findLine($proxyLines, "throw new RuntimeException('line map'");
            $this->assertSame(
                ['file' => $originFile, 'line' => $originThrowLine],
                LineMapFixer::resolveLocation($proxyFile, $proxyThrowLine)
            );

            // 3. Synthetic AOP boilerplate line must remain unmapped
            $proxyBoilerplateLine = $this->findLine($proxyLines, '$__function__ = __FUNCTION__;');
            $this->assertSame(
                ['file' => $proxyFile, 'line' => $proxyBoilerplateLine],
                LineMapFixer::resolveLocation($proxyFile, $proxyBoilerplateLine)
            );

            // 4. Throw inside closure assigned to variable
            $originClosureThrow = $this->findLine($originLines, "throw new RuntimeException('closure line map')");
            $proxyClosureThrow = $this->findLine($proxyLines, "throw new RuntimeException('closure line map')");
            $this->assertSame(
                ['file' => $originFile, 'line' => $originClosureThrow],
                LineMapFixer::resolveLocation($proxyFile, $proxyClosureThrow)
            );

            // 5. Throw after rewritten __FILE__ / __DIR__ / __METHOD__
            $originAfterMagic = $this->findLine($originLines, 'throw new RuntimeException($method)');
            $proxyAfterMagic = $this->findLine($proxyLines, 'throw new RuntimeException($method)');
            $this->assertSame(
                ['file' => $originFile, 'line' => $originAfterMagic],
                LineMapFixer::resolveLocation($proxyFile, $proxyAfterMagic)
            );

            // 6. Dynamic static call `self::$method()` succeeds and maps accurately
            $originDynamicCall = $this->findLine($originLines, 'return self::$method();');
            $proxyDynamicCall = $this->findLine($proxyLines, 'return self::$method();');
            $this->assertSame(
                ['file' => $originFile, 'line' => $originDynamicCall],
                LineMapFixer::resolveLocation($proxyFile, $proxyDynamicCall)
            );

            // 7. Match arm throw maps accurately
            $originMatchThrow = $this->findLine($originLines, "throw new RuntimeException('match line map')");
            $proxyMatchThrow = $this->findLine($proxyLines, "throw new RuntimeException('match line map')");
            $this->assertSame(
                ['file' => $originFile, 'line' => $originMatchThrow],
                LineMapFixer::resolveLocation($proxyFile, $proxyMatchThrow)
            );
        } finally {
            @unlink($proxyFile);
            @rmdir($directory);
        }
    }

    public function testLineMapPrinterTracksArrowPropertyHook(): void
    {
        $ast = new Ast();
        $code = <<<'PHP'
<?php
namespace App;

class HookStub
{
    public string $name {
        get => throw new \RuntimeException('hook');
    }
}
PHP;
        $stmts = $ast->parse($code);
        $printer = new LineMapPrinter();
        $result = $printer->printWithLineMap($stmts);

        $proxyLines = explode("\n", $result['code']);
        $hookProxyLine = $this->findLine($proxyLines, "get => throw new \\RuntimeException('hook')");

        $matched = array_filter(
            $result['ranges'],
            static fn (array $range): bool => $range[0] <= $hookProxyLine && $range[1] >= $hookProxyLine
        );
        $this->assertNotEmpty($matched);
        $range = reset($matched);
        $this->assertSame(7, min($range[3], $range[2] + ($hookProxyLine - $range[0])));
    }

    /**
     * @param string[] $lines
     */
    private function findLine(array $lines, string $needle): int
    {
        foreach ($lines as $index => $line) {
            if (str_contains($line, $needle)) {
                return $index + 1;
            }
        }
        $this->fail(sprintf('Could not find "%s" in source lines.', $needle));
    }
}
