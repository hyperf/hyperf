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

use Hyperf\Context\ApplicationContext;
use Hyperf\Di\LazyLoader\LazyLoader;
use HyperfTest\Di\Stub\LazyLoad\ChildLazyLoadInterface;
use HyperfTest\Di\Stub\LazyLoad\SampleLazyLoadService;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionMethod;

/**
 * @internal
 * @coversNothing
 */
#[CoversNothing]
class LazyLoaderTest extends TestCase
{
    public function testGeneratedProxyForwardsInheritedPublicMethods()
    {
        $proxyClass = 'HyperfLazy\Test\SampleLazyLoadServiceProxy';
        $code = $this->generateProxy($proxyClass, SampleLazyLoadService::class);

        $this->assertStringContainsString('public function show(): string', $code);
        $this->assertStringContainsString(
            'public function context(\Hyperf\Context\ApplicationContext $context): void',
            $code
        );
        $this->assertStringContainsString(
            'public function merge(\HyperfTest\Di\Stub\LazyLoad\AbstractLazyLoadService $other): \HyperfTest\Di\Stub\LazyLoad\AbstractLazyLoadService',
            $code
        );
        $this->assertSame(1, substr_count($code, 'public function foo('));

        if (! class_exists($proxyClass, false)) {
            eval(substr($code, 5));
        }

        $target = new SampleLazyLoadService('Hello world');
        ApplicationContext::setContainer(new class($target) implements ContainerInterface {
            public function __construct(private object $target)
            {
            }

            public function get($id)
            {
                return $this->target;
            }

            public function has($id): bool
            {
                return true;
            }
        });

        $proxy = new $proxyClass();
        $this->assertSame('Hello world', $proxy->show());
    }

    public function testGeneratedProxyIncludesInheritedInterfaceMethods()
    {
        $proxyClass = 'HyperfLazy\Test\ChildLazyLoadInterfaceProxy';
        $code = $this->generateProxy($proxyClass, ChildLazyLoadInterface::class);

        $this->assertStringContainsString('public function childMethod(): string', $code);
        $this->assertStringContainsString('public function parentMethod(): string', $code);
    }

    private function generateProxy(string $proxyClass, string $targetClass): string
    {
        $loader = (new ReflectionClass(LazyLoader::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(LazyLoader::class, 'generatorLazyProxy');
        return $method->invoke($loader, $proxyClass, $targetClass);
    }
}
