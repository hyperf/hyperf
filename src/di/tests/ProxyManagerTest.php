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

namespace HyperfTest\Di;

use Hyperf\Di\Annotation\AspectCollector;
use Hyperf\Di\Annotation\ScanConfig;
use Hyperf\Di\Aop\LineMapFixer;
use Hyperf\Di\Aop\ProxyManager;
use Hyperf\Di\ReflectionManager;
use HyperfTest\Di\Stub\Ast\BarAspect;
use HyperfTest\Di\Stub\ThrowingStub;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * @internal
 * @coversNothing
 */
#[CoversNothing]
class ProxyManagerTest extends TestCase
{
    protected function tearDown(): void
    {
        AspectCollector::clear();
        ReflectionManager::clear();
        LineMapFixer::clearCache();
    }

    public function testInlineLineMapGenerationAndToggle(): void
    {
        $directory = sys_get_temp_dir() . '/hyperf-proxy-manager-' . uniqid();
        mkdir($directory);
        $originFile = (new ReflectionClass(ThrowingStub::class))->getFileName();
        $classMap = [ThrowingStub::class => $originFile];
        AspectCollector::setAround(BarAspect::class, [ThrowingStub::class], []);

        try {
            $manager = new ProxyManager($classMap, $directory, true);
            $proxies = $manager->getProxies();
            $this->assertArrayHasKey(ThrowingStub::class, $proxies);
            $proxyFile = $proxies[ThrowingStub::class];

            $this->assertFileExists($proxyFile);
            $this->assertFileDoesNotExist($directory . '/line-map.php');
            $this->assertTrue(LineMapFixer::hasInlineLineMap($proxyFile));

            // Disabling lineMap regenerates the proxy without the trailing comment.
            new ProxyManager($classMap, $directory, false);
            $this->assertFalse(LineMapFixer::hasInlineLineMap($proxyFile));

            // Re-enabling lineMap regenerates the proxy with the trailing comment.
            new ProxyManager($classMap, $directory, true);
            $this->assertTrue(LineMapFixer::hasInlineLineMap($proxyFile));
        } finally {
            foreach (glob($directory . '/*.proxy.php') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($directory);
        }
    }

    public function testScanConfigResolveLineMap(): void
    {
        $resolve = new ReflectionMethod(ScanConfig::class, 'resolveLineMap');

        $this->assertTrue($resolve->invoke(null, true));
        $this->assertFalse($resolve->invoke(null, false));
        $this->assertTrue($resolve->invoke(null, 1));
        $this->assertFalse($resolve->invoke(null, 0));
        $this->assertTrue($resolve->invoke(null, [1]));
        $this->assertFalse($resolve->invoke(null, [0]));
        $this->assertFalse($resolve->invoke(null, 'false'));
        $this->assertFalse($resolve->invoke(null, ['false']));
        $this->assertFalse($resolve->invoke(null, ['off']));
        $this->assertFalse($resolve->invoke(null, ['0']));
        $this->assertTrue($resolve->invoke(null, 'true'));
        $this->assertTrue($resolve->invoke(null, ['true']));
        $this->assertTrue($resolve->invoke(null, []));
        $this->assertFalse($resolve->invoke(null, [true, false]));
        $this->assertTrue($resolve->invoke(null, [false, true]));
    }
}
