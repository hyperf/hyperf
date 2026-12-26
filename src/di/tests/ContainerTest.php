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

use Hyperf\Coroutine\Coroutine;
use Hyperf\Di\Container;
use Hyperf\Di\Definition\DefinitionSource;
use Hyperf\Di\Exception\CircularDependencyException;
use Hyperf\Di\Exception\DependencyException;
use Hyperf\Di\Exception\NotFoundException;
use Hyperf\Di\Resolver\DepthGuard;
use Hyperf\Engine\Channel;
use HyperfTest\Di\Stub\Bar;
use HyperfTest\Di\Stub\Container\ContainerProxy;
use HyperfTest\Di\Stub\Foo;
use HyperfTest\Di\Stub\FooInterface;
use Mockery;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Container\NotFoundExceptionInterface;
use stdClass;
use Throwable;

use function Hyperf\Coroutine\go;

/**
 * @internal
 * @coversNothing
 */
#[CoversNothing]
class ContainerTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
    }

    public function testHas()
    {
        $container = new Container(new DefinitionSource([]));
        $this->assertFalse($container->has(FooInterface::class));
        $this->assertFalse($container->has(NotExistClass::class));
        $this->assertTrue($container->has(Foo::class));
    }

    public function testSet()
    {
        $container = new Container(new DefinitionSource([]));
        $subject = new Foo();
        $this->assertFalse($container->has(FooInterface::class));
        $container->set(FooInterface::class, $subject);
        $this->assertTrue($container->has(FooInterface::class));
        $this->assertSame($subject, $container->get(FooInterface::class));
    }

    public function testDefine()
    {
        $container = new Container(new DefinitionSource([]));
        $container->define(FooInterface::class, Foo::class);
        $this->assertTrue($container->has(FooInterface::class));
        $this->assertInstanceOf(Foo::class, $container->make(FooInterface::class));

        $container->define(FooInterface::class, function () {
            return Mockery::mock(Bar::class);
        });
        $this->assertInstanceOf(Bar::class, $foo = $container->make(FooInterface::class));
    }

    public function testPsrContainer()
    {
        $this->assertInstanceOf(Container::class, new ContainerProxy());
    }

    public function testUnset()
    {
        $container = new Container(new DefinitionSource([]));

        $container->set('test', $id = uniqid());
        $this->assertTrue($container->has('test'));
        $this->assertSame($id, $container->get('test'));

        $container->unbind('test');
        $this->assertFalse($container->has('test'));
    }

    public function testConcurrentGetReturnsSameInstance()
    {
        if (! Coroutine::inCoroutine()) {
            $this->markTestSkipped('Requires coroutine context.');
        }

        $invocations = 0;
        $started = new Channel(1);
        $release = new Channel(1);
        $container = new Container(new DefinitionSource([]));
        $container->define('concurrent.service', static function () use (&$invocations, $started, $release) {
            ++$invocations;
            $started->push(true);
            $release->pop(1);
            return new stdClass();
        });

        $results = new Channel(3);
        for ($i = 0; $i < 3; ++$i) {
            go(static function () use ($container, $results) {
                $results->push($container->get('concurrent.service'));
            });
        }

        $this->assertTrue($started->pop(1));
        $release->push(true);

        $obj1 = $results->pop(1);
        $obj2 = $results->pop(1);
        $obj3 = $results->pop(1);

        $this->assertSame(1, $invocations);
        $this->assertInstanceOf(stdClass::class, $obj1);
        $this->assertSame($obj1, $obj2);
        $this->assertSame($obj1, $obj3);
    }

    public function testConcurrentGetNullEntry()
    {
        if (! Coroutine::inCoroutine()) {
            $this->markTestSkipped('Requires coroutine context.');
        }

        $invocations = 0;
        $started = new Channel(1);
        $release = new Channel(1);
        $container = new Container(new DefinitionSource([]));
        $container->define('concurrent.null', static function () use (&$invocations, $started, $release) {
            ++$invocations;
            $started->push(true);
            $release->pop(1);
            return null;
        });

        $results = new Channel(2);
        for ($i = 0; $i < 2; ++$i) {
            go(static function () use ($container, $results) {
                $results->push(['value' => $container->get('concurrent.null')]);
            });
        }

        $this->assertTrue($started->pop(1));
        $release->push(true);

        $res1 = $results->pop(1);
        $res2 = $results->pop(1);

        $this->assertSame(1, $invocations);
        $this->assertSame(['value' => null], $res1);
        $this->assertSame(['value' => null], $res2);
        $this->assertNull($container->get('concurrent.null'));
        $this->assertSame(1, $invocations);
    }

    public function testConcurrentGetPropagatesOriginalExceptionAndAllowsRetry()
    {
        if (! Coroutine::inCoroutine()) {
            $this->markTestSkipped('Requires coroutine context.');
        }

        $invocations = 0;
        $started = new Channel(1);
        $release = new Channel(1);
        $container = new Container(new DefinitionSource([]));
        $container->define('concurrent.error', static function () use (&$invocations, $started, $release) {
            ++$invocations;
            if ($invocations === 1) {
                $started->push(true);
                $release->pop(1);
                throw new class('entry missing', 404) extends NotFoundException {
                    public function __construct(string $message, int $code)
                    {
                        parent::__construct($message, $code);
                    }
                };
            }
            return 'recovered';
        });

        $errors = new Channel(2);
        for ($i = 0; $i < 2; ++$i) {
            go(static function () use ($container, $errors) {
                try {
                    $container->get('concurrent.error');
                    $errors->push(null);
                } catch (Throwable $throwable) {
                    $errors->push($throwable);
                }
            });
        }

        $this->assertTrue($started->pop(1));
        $release->push(true);

        $err1 = $errors->pop(1);
        $err2 = $errors->pop(1);

        $this->assertSame(1, $invocations);
        $this->assertInstanceOf(NotFoundExceptionInterface::class, $err1);
        $this->assertSame('entry missing', $err1->getMessage());
        $this->assertSame(404, $err1->getCode());
        $this->assertSame($err1, $err2);

        // Subsequent call after failure should retry cleanly
        $this->assertSame('recovered', $container->get('concurrent.error'));
        $this->assertSame(2, $invocations);
    }

    public function testSameCoroutineCircularDependencyNotDeadlocked()
    {
        if (! Coroutine::inCoroutine()) {
            $this->markTestSkipped('Requires coroutine context.');
        }

        $container = new Container(new DefinitionSource([]));
        $container->define('cycle.a', static fn ($c) => $c->get('cycle.b'));
        $container->define('cycle.b', static fn ($c) => $c->get('cycle.a'));

        DepthGuard::getInstance()->setDepthLimit(10);
        try {
            $this->expectException(CircularDependencyException::class);
            $this->expectExceptionMessageMatches('/cycle\.a.*cycle\.b.*cycle\.a/');
            $container->get('cycle.a');
        } finally {
            DepthGuard::getInstance()->setDepthLimit(500);
        }
    }

    public function testCrossCoroutineCircularDependencyNotDeadlocked()
    {
        if (! Coroutine::inCoroutine()) {
            $this->markTestSkipped('Requires coroutine context.');
        }

        $releaseA = new Channel(1);
        $bStarted = new Channel(1);
        $aCalls = 0;
        $bCalls = 0;
        $container = new Container(new DefinitionSource([]));

        $container->define('cross.a', static function ($c) use ($releaseA, &$aCalls) {
            if (++$aCalls === 1) {
                $releaseA->pop(1);
            }
            return $c->get('cross.b');
        });
        $container->define('cross.b', static function ($c) use ($bStarted, &$bCalls) {
            if (++$bCalls === 1) {
                $bStarted->push(true);
            }
            return $c->get('cross.a');
        });

        DepthGuard::getInstance()->setDepthLimit(10);
        try {
            $errors = new Channel(2);
            go(static function () use ($container, $errors) {
                try {
                    $container->get('cross.a');
                    $errors->push(null);
                } catch (Throwable $throwable) {
                    $errors->push($throwable);
                }
            });
            go(static function () use ($container, $errors) {
                try {
                    $container->get('cross.b');
                    $errors->push(null);
                } catch (Throwable $throwable) {
                    $errors->push($throwable);
                }
            });

            $this->assertTrue($bStarted->pop(1));
            $releaseA->push(true);

            $err1 = $errors->pop(2);
            $err2 = $errors->pop(2);

            $this->assertInstanceOf(CircularDependencyException::class, $err1);
            $this->assertInstanceOf(CircularDependencyException::class, $err2);
        } finally {
            DepthGuard::getInstance()->setDepthLimit(500);
        }
    }

    public function testConcurrentGetTimeout()
    {
        if (! Coroutine::inCoroutine()) {
            $this->markTestSkipped('Requires coroutine context.');
        }

        $release = new Channel(1);
        $started = new Channel(1);
        $container = new class(new DefinitionSource([])) extends Container {
            protected float $waitTimeout = 0.02;
        };
        $container->define('slow.service', static function () use ($started, $release) {
            $started->push(true);
            $release->pop(1);
            return new stdClass();
        });

        $leaderResult = new Channel(1);
        $waiterError = new Channel(1);

        go(static function () use ($container, $leaderResult) {
            $leaderResult->push($container->get('slow.service'));
        });

        $this->assertTrue($started->pop(1));

        go(static function () use ($container, $waiterError) {
            try {
                $container->get('slow.service');
                $waiterError->push(null);
            } catch (Throwable $throwable) {
                $waiterError->push($throwable);
            }
        });

        $err = $waiterError->pop(1);
        $this->assertInstanceOf(DependencyException::class, $err);
        $this->assertStringContainsString('timed out', $err->getMessage());

        $release->push(true);
        $obj = $leaderResult->pop(1);
        $this->assertInstanceOf(stdClass::class, $obj);
        $this->assertSame($obj, $container->get('slow.service'));
    }
}
