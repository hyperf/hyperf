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

namespace HyperfTest\Server;

use Hyperf\Contract\MiddlewareInitializerInterface;
use Hyperf\Server\Event;
use Hyperf\Server\Server;
use Mockery;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Swoole\Server as SwooleServer;
use Swoole\Server\Port as SwoolePort;

/**
 * @internal
 * @coversNothing
 */
#[CoversNothing]
class ServerTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
    }

    public function testInitCoreMiddlewareCalledOnceForMultipleEventsOnSameCallback(): void
    {
        $wsCallback = $this->createInitializerCallback();

        $container = Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with('ws.server')->andReturn($wsCallback);

        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldNotReceive('warning');

        $eventDispatcher = Mockery::mock(EventDispatcherInterface::class);

        $registeredEvents = [];
        $swooleServer = Mockery::mock(SwooleServer::class);
        $swooleServer->shouldReceive('on')->andReturnUsing(static function (string $event, callable $callback) use (&$registeredEvents): bool {
            $registeredEvents[$event] = $callback;
            return true;
        });

        $server = $this->createServer($container, $logger, $eventDispatcher);
        $server->registerEvents($swooleServer, [
            Event::ON_HAND_SHAKE => ['ws.server', 'onHandShake'],
            Event::ON_MESSAGE => ['ws.server', 'onMessage'],
            Event::ON_CLOSE => ['ws.server', 'onClose'],
        ], 'ws');

        $this->assertSame(['ws'], $wsCallback->initializedServers);
        $this->assertSame([
            Event::ON_HAND_SHAKE => [$wsCallback, 'onHandShake'],
            Event::ON_MESSAGE => [$wsCallback, 'onMessage'],
            Event::ON_CLOSE => [$wsCallback, 'onClose'],
        ], $registeredEvents);
    }

    public function testInitCoreMiddlewareCalledOncePerCallbackInHybridHttpAndWebSocketServer(): void
    {
        $httpCallback = $this->createInitializerCallback(withSetServerName: true);
        $wsCallback = $this->createInitializerCallback();

        $container = Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with('http.server')->andReturn($httpCallback);
        $container->shouldReceive('get')->with('ws.server')->andReturn($wsCallback);

        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldNotReceive('warning');

        $eventDispatcher = Mockery::mock(EventDispatcherInterface::class);

        $registeredEvents = [];
        $swooleServer = Mockery::mock(SwooleServer::class);
        $swooleServer->shouldReceive('on')->andReturnUsing(static function (string $event, callable $callback) use (&$registeredEvents): bool {
            $registeredEvents[$event] = $callback;
            return true;
        });

        $server = $this->createServer($container, $logger, $eventDispatcher);
        $server->registerEvents($swooleServer, [
            Event::ON_REQUEST => ['http.server', 'onRequest'],
            Event::ON_HAND_SHAKE => ['ws.server', 'onHandShake'],
            Event::ON_MESSAGE => ['ws.server', 'onMessage'],
            Event::ON_CLOSE => ['ws.server', 'onClose'],
        ], 'ws');

        $this->assertSame(['ws'], $httpCallback->initializedServers);
        $this->assertSame('ws', $httpCallback->serverName);
        $this->assertSame(['ws'], $wsCallback->initializedServers);
        $this->assertSame([
            Event::ON_REQUEST => [$httpCallback, 'onRequest'],
            Event::ON_HAND_SHAKE => [$wsCallback, 'onHandShake'],
            Event::ON_MESSAGE => [$wsCallback, 'onMessage'],
            Event::ON_CLOSE => [$wsCallback, 'onClose'],
        ], $registeredEvents);
    }

    public function testInitCoreMiddlewareDeduplicatesDifferentClassNamesResolvingToSameInstance(): void
    {
        $sharedCallback = $this->createInitializerCallback();

        $container = Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with('ws.alias.a')->andReturn($sharedCallback);
        $container->shouldReceive('get')->with('ws.alias.b')->andReturn($sharedCallback);

        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldNotReceive('warning');

        $eventDispatcher = Mockery::mock(EventDispatcherInterface::class);

        $swooleServer = Mockery::mock(SwooleServer::class);
        $swooleServer->shouldReceive('on')->twice();

        $server = $this->createServer($container, $logger, $eventDispatcher);
        $server->registerEvents($swooleServer, [
            Event::ON_HAND_SHAKE => ['ws.alias.a', 'onHandShake'],
            Event::ON_MESSAGE => ['ws.alias.b', 'onMessage'],
        ], 'ws');

        $this->assertSame(['ws'], $sharedCallback->initializedServers);
    }

    public function testInitCoreMiddlewareInitializesDistinctInstancesForSameClassName(): void
    {
        $firstInstance = $this->createInitializerCallback();
        $secondInstance = $this->createInitializerCallback();

        $container = Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with('factory.server')->andReturn($firstInstance, $secondInstance);

        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldNotReceive('warning');

        $eventDispatcher = Mockery::mock(EventDispatcherInterface::class);

        $swooleServer = Mockery::mock(SwooleServer::class);
        $swooleServer->shouldReceive('on')->twice();

        $server = $this->createServer($container, $logger, $eventDispatcher);
        $server->registerEvents($swooleServer, [
            Event::ON_HAND_SHAKE => ['factory.server', 'onHandShake'],
            Event::ON_MESSAGE => ['factory.server', 'onMessage'],
        ], 'ws');

        $this->assertSame(['ws'], $firstInstance->initializedServers);
        $this->assertSame(['ws'], $secondInstance->initializedServers);
    }

    public function testInitCoreMiddlewareCalledOncePerPortAcrossMultipleServers(): void
    {
        $httpCallback = $this->createInitializerCallback(withSetServerName: true);
        $wsCallback = $this->createInitializerCallback();

        $container = Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with('http.server')->andReturn($httpCallback);
        $container->shouldReceive('get')->with('ws.server')->andReturn($wsCallback);

        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldNotReceive('warning');

        $eventDispatcher = Mockery::mock(EventDispatcherInterface::class);

        $mainServer = Mockery::mock(SwooleServer::class);
        $mainServer->shouldReceive('on')->once();

        $slavePort = Mockery::mock(SwoolePort::class);
        $slavePort->shouldReceive('on')->times(3);

        $server = $this->createServer($container, $logger, $eventDispatcher);
        $server->registerEvents($mainServer, [
            Event::ON_REQUEST => ['http.server', 'onRequest'],
        ], 'http');
        $server->registerEvents($slavePort, [
            Event::ON_HAND_SHAKE => ['ws.server', 'onHandShake'],
            Event::ON_MESSAGE => ['ws.server', 'onMessage'],
            Event::ON_CLOSE => ['ws.server', 'onClose'],
        ], 'ws');

        $this->assertSame(['http'], $httpCallback->initializedServers);
        $this->assertSame(['ws'], $wsCallback->initializedServers);
    }

    public function testInitCoreMiddlewareReinitializedWhenSameCallbackReusedOnDifferentServerName(): void
    {
        $sharedCallback = $this->createInitializerCallback(withSetServerName: true);

        $container = Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with('ws.server')->andReturn($sharedCallback);

        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('warning')->times(2);

        $eventDispatcher = Mockery::mock(EventDispatcherInterface::class);

        $mainServer = Mockery::mock(SwooleServer::class);
        $mainServer->shouldReceive('on')->twice();

        $slavePort = Mockery::mock(SwoolePort::class);
        $slavePort->shouldReceive('on')->twice();

        $server = $this->createServer($container, $logger, $eventDispatcher);
        $server->registerEvents($mainServer, [
            Event::ON_HAND_SHAKE => ['ws.server', 'onHandShake'],
            Event::ON_MESSAGE => ['ws.server', 'onMessage'],
        ], 'ws1');
        $server->registerEvents($slavePort, [
            Event::ON_HAND_SHAKE => ['ws.server', 'onHandShake'],
            Event::ON_MESSAGE => ['ws.server', 'onMessage'],
        ], 'ws2');

        $this->assertSame(['ws1', 'ws2'], $sharedCallback->initializedServers);
        $this->assertSame('ws2', $sharedCallback->serverName);
    }

    public function testNonSwooleEventsClosureAndPlainCallbacksHandledProperly(): void
    {
        $wsCallback = $this->createInitializerCallback();
        $plainCallback = new class {
            public function onStart(): void
            {
            }
        };

        $container = Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with('ws.server')->andReturn($wsCallback);
        $container->shouldReceive('get')->with('plain.callback')->andReturn($plainCallback);

        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldNotReceive('warning');

        $eventDispatcher = Mockery::mock(EventDispatcherInterface::class);

        $registeredEvents = [];
        $swooleServer = Mockery::mock(SwooleServer::class);
        $swooleServer->shouldReceive('on')->andReturnUsing(static function (string $event, callable $callback) use (&$registeredEvents): bool {
            $registeredEvents[$event] = $callback;
            return true;
        });

        $workerStartClosure = static function (): void {
        };

        $server = $this->createServer($container, $logger, $eventDispatcher);
        $server->registerEvents($swooleServer, [
            Event::ON_BEFORE_START => ['ws.server', 'beforeStart'],
            Event::ON_START => ['plain.callback', 'onStart'],
            Event::ON_WORKER_START => $workerStartClosure,
            Event::ON_HAND_SHAKE => ['ws.server', 'onHandShake'],
            Event::ON_CLOSE => ['ws.server', 'onClose'],
        ], 'ws');

        $this->assertSame(['ws'], $wsCallback->initializedServers);
        $this->assertArrayNotHasKey(Event::ON_BEFORE_START, $registeredEvents);
        $this->assertSame([$plainCallback, 'onStart'], $registeredEvents[Event::ON_START]);
        $this->assertSame($workerStartClosure, $registeredEvents[Event::ON_WORKER_START]);
        $this->assertSame([$wsCallback, 'onHandShake'], $registeredEvents[Event::ON_HAND_SHAKE]);
        $this->assertSame([$wsCallback, 'onClose'], $registeredEvents[Event::ON_CLOSE]);
    }

    private function createServer(
        ContainerInterface $container,
        LoggerInterface $logger,
        EventDispatcherInterface $eventDispatcher
    ): object {
        return new class($container, $logger, $eventDispatcher) extends Server {
            public function registerEvents(SwoolePort|SwooleServer $server, array $events, string $serverName): void
            {
                $this->registerSwooleEvents($server, $events, $serverName);
            }
        };
    }

    private function createInitializerCallback(bool $withSetServerName = false): object
    {
        if ($withSetServerName) {
            return new class implements MiddlewareInitializerInterface {
                public array $initializedServers = [];

                public ?string $serverName = null;

                public function setServerName(string $serverName): void
                {
                    $this->serverName = $serverName;
                }

                public function initCoreMiddleware(string $serverName): void
                {
                    $this->initializedServers[] = $serverName;
                }

                public function onRequest(): void
                {
                }

                public function onHandShake(): void
                {
                }

                public function onMessage(): void
                {
                }

                public function onClose(): void
                {
                }
            };
        }

        return new class implements MiddlewareInitializerInterface {
            public array $initializedServers = [];

            public function initCoreMiddleware(string $serverName): void
            {
                $this->initializedServers[] = $serverName;
            }

            public function onHandShake(): void
            {
            }

            public function onMessage(): void
            {
            }

            public function onClose(): void
            {
            }

            public function beforeStart(): void
            {
            }
        };
    }
}
