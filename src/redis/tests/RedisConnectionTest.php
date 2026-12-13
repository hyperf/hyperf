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

namespace HyperfTest\Redis;

use Hyperf\Config\Config;
use Hyperf\Context\ApplicationContext;
use Hyperf\Context\Context;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Di\Container;
use Hyperf\Pool\Channel;
use Hyperf\Pool\Exception\ConnectionException;
use Hyperf\Pool\LowFrequencyInterface;
use Hyperf\Pool\Pool;
use Hyperf\Pool\PoolOption;
use Hyperf\Redis\Frequency;
use Hyperf\Redis\Pool\PoolFactory;
use Hyperf\Redis\Pool\RedisPool;
use Hyperf\Redis\Redis as HyperfRedis;
use Hyperf\Redis\RedisConnection;
use Hyperf\Support\Reflection\ClassInvoker;
use HyperfTest\Redis\Stub\RedisConnectionStub;
use HyperfTest\Redis\Stub\RedisPoolStub;
use Mockery;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Redis;
use RedisCluster;
use RedisException;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
#[CoversNothing]
class RedisConnectionTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
    }

    public function testRedisConnectionConfig()
    {
        $pool = $this->getRedisPool();

        $config = $pool->get()->getConfig();

        $this->assertSame([
            'host' => 'redis',
            'port' => 16379,
            'auth' => 'redis',
            'db' => 0,
            'timeout' => 0.0,
            'reserved' => null,
            'retry_interval' => 5,
            'read_timeout' => 3.0,
            'cluster' => [
                'enable' => false,
                'name' => null,
                'seeds' => [
                    '127.0.0.1:6379',
                ],
                'read_timeout' => 0.0,
                'persistent' => false,
                'context' => [
                    'stream' => ['cafile' => 'foo-cafile', 'verify_peer' => true],
                ],
            ],
            'sentinel' => [
                'enable' => false,
                'master_name' => '',
                'nodes' => [],
                'persistent' => '',
                'read_timeout' => 0,
            ],
            'options' => [],
            'context' => [
                'stream' => ['cafile' => 'foo-cafile', 'verify_peer' => true],
            ],
            'event' => [
                'enable' => false,
            ],
            'pool' => [
                'min_connections' => 1,
                'max_connections' => 30,
                'connect_timeout' => 10.0,
                'wait_timeout' => 3.0,
                'heartbeat' => -1,
                'max_idle_time' => 1,
            ],
        ], $config);
    }

    public function testRedisPoolConfig()
    {
        $pool = $this->getRedisPool();

        $config = $pool->getConfig();

        $this->assertSame($this->getDefaultPoolConfig(), $config);
    }

    public function testRedisConnectionReconnect()
    {
        $pool = $this->getRedisPool();

        $connection = $pool->get()->getConnection();
        $this->assertSame(null, $connection->getDatabase());

        $connection->setDatabase(2);
        $connection->reconnect();
        $this->assertSame(2, $connection->getDatabase());

        $connection->release();
        $connection = $pool->get()->getConnection();
        $this->assertSame(null, $connection->getDatabase());
    }

    public function testRedisConnectionLog()
    {
        $container = Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('has')->with(StdoutLoggerInterface::class)->andReturnTrue();
        $container->shouldReceive('get')->with(StdoutLoggerInterface::class)->andReturn($logger = Mockery::mock(StdoutLoggerInterface::class));
        $container->shouldReceive('has')->with(StdoutLoggerInterface::class)->andReturnFalse();
        $container->shouldReceive('has')->with(EventDispatcherInterface::class)->andReturnFalse();

        $logger->shouldReceive('log')->once();

        $conn = new RedisConnectionStub($container, Mockery::mock(Pool::class), []);
        $conn = new ClassInvoker($conn);
        $conn->log('xxxx');
        $this->assertTrue(true);
    }

    public function testRedisCloseInLowFrequency()
    {
        $pool = $this->getRedisPool();

        $connection1 = $pool->get()->getConnection();
        $connection2 = $pool->get()->getConnection();
        $connection3 = $pool->get()->getConnection();

        $this->assertSame(3, $pool->getCurrentConnections());

        $connection1->release();
        $connection2->release();
        $connection3->release();

        $this->assertSame(3, $pool->getCurrentConnections());

        $connection = $pool->get()->getConnection();

        $this->assertSame(1, $pool->getCurrentConnections());

        $connection->release();
    }

    public function testReconnectThrowsAndClosesWhenAuthFails()
    {
        $redis = Mockery::mock(Redis::class);
        $redis->shouldReceive('auth')->once()->with('secret')->andReturnFalse();
        $redis->shouldReceive('getLastError')->once()->andReturn('WRONGPASS invalid password');
        $redis->shouldNotReceive('select');
        $redis->shouldReceive('close')->once()->andReturnTrue();

        $container = Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('has')->with(StdoutLoggerInterface::class)->andReturnFalse();
        $container->shouldReceive('has')->with(EventDispatcherInterface::class)->andReturnFalse();

        try {
            $this->makeMockedRedisConnection($container, Mockery::mock(Pool::class), [
                'host' => '127.0.0.1',
                'port' => 6379,
                'auth' => 'secret',
                'db' => 2,
            ], $redis);
            $this->fail('Expected ConnectionException when Redis auth fails.');
        } catch (ConnectionException $exception) {
            $this->assertStringContainsString('WRONGPASS invalid password', $exception->getMessage());
            $this->assertStringNotContainsString('secret', $exception->getMessage());
        }
    }

    public function testReconnectThrowsAndClosesWhenSelectFails()
    {
        $redis = Mockery::mock(Redis::class);
        $redis->shouldReceive('auth')->once()->with('secret')->andReturnTrue();
        $redis->shouldReceive('select')->once()->with(2)->andReturnFalse();
        $redis->shouldReceive('getLastError')->once()->andReturn('ERR DB index is out of range');
        $redis->shouldReceive('close')->once()->andReturnTrue();

        $container = Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('has')->with(StdoutLoggerInterface::class)->andReturnFalse();
        $container->shouldReceive('has')->with(EventDispatcherInterface::class)->andReturnFalse();

        try {
            $this->makeMockedRedisConnection($container, Mockery::mock(Pool::class), [
                'host' => '127.0.0.1',
                'port' => 6379,
                'auth' => 'secret',
                'db' => 2,
            ], $redis);
            $this->fail('Expected ConnectionException when Redis select fails.');
        } catch (ConnectionException $exception) {
            $this->assertSame('Redis select database 2 failed: ERR DB index is out of range', $exception->getMessage());
        }
    }

    public function testReconnectClosesConnectionWhenAuthThrows()
    {
        $redis = Mockery::mock(Redis::class);
        $redis->shouldReceive('auth')->once()->with('secret')->andThrow(new RuntimeException('socket closed'));
        $redis->shouldReceive('close')->once()->andReturnTrue();

        $container = Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('has')->with(StdoutLoggerInterface::class)->andReturnFalse();
        $container->shouldReceive('has')->with(EventDispatcherInterface::class)->andReturnFalse();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('socket closed');

        $this->makeMockedRedisConnection($container, Mockery::mock(Pool::class), [
            'host' => '127.0.0.1',
            'port' => 6379,
            'auth' => 'secret',
            'db' => 2,
        ], $redis);
    }

    public function testReleaseRestoresNonZeroDefaultDbWhenSelectedZero()
    {
        $pool = Mockery::mock(Pool::class);
        $pool->shouldReceive('getOption')->andReturn(new PoolOption());
        $pool->shouldReceive('release')->once();

        $container = Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('has')->with(StdoutLoggerInterface::class)->andReturnFalse();
        $container->shouldReceive('has')->with(EventDispatcherInterface::class)->andReturnFalse();

        $connection = new RedisConnectionStub($container, $pool, ['db' => 2]);

        $connection->setDatabase(0);
        $connection->release();

        $this->assertSame(2, $connection->db);
        $this->assertNull($connection->getDatabase());
    }

    public function testReleaseInvalidatesConnectionWhenRestoreSelectFails()
    {
        $pool = Mockery::mock(Pool::class);
        $pool->shouldReceive('getOption')->andReturn(new PoolOption());
        $pool->shouldReceive('release')->once();

        $container = Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('has')->with(StdoutLoggerInterface::class)->andReturnFalse();
        $container->shouldReceive('has')->with(EventDispatcherInterface::class)->andReturnFalse();

        $connection = new class($container, $pool, ['db' => 2]) extends RedisConnection {
            public function reconnect(): bool
            {
                $this->lastUseTime = microtime(true);
                return true;
            }

            public function select($db)
            {
                return false;
            }

            public function getDatabase(): ?int
            {
                return $this->database;
            }
        };

        $connection->setDatabase(0);
        $connection->release();

        $this->assertSame(0.0, $connection->getLastUseTime());
        $this->assertNull($connection->getDatabase());
    }

    public function testReleaseReturnsConnectionWhenRestoreSelectThrows()
    {
        $pool = Mockery::mock(Pool::class);
        $pool->shouldReceive('getOption')->andReturn(new PoolOption());
        $pool->shouldReceive('release')->once();

        $container = Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('has')->with(StdoutLoggerInterface::class)->andReturnFalse();
        $container->shouldReceive('has')->with(EventDispatcherInterface::class)->andReturnFalse();

        $connection = new class($container, $pool, ['db' => 2]) extends RedisConnection {
            public function reconnect(): bool
            {
                $this->lastUseTime = microtime(true);
                return true;
            }

            public function select($db)
            {
                throw new RedisException('Connection lost');
            }

            public function getDatabase(): ?int
            {
                return $this->database;
            }
        };

        $connection->setDatabase(0);
        $connection->release();

        $this->assertSame(0.0, $connection->getLastUseTime());
        $this->assertNull($connection->getDatabase());
    }

    public function testReconnectSkipsSelectForCluster()
    {
        $redis = Mockery::mock(RedisCluster::class);
        $redis->shouldNotReceive('select');

        $container = Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('has')->with(StdoutLoggerInterface::class)->andReturnFalse();
        $container->shouldReceive('has')->with(EventDispatcherInterface::class)->andReturnFalse();

        $connection = new class($container, Mockery::mock(Pool::class), ['host' => '127.0.0.1', 'port' => 6379, 'db' => 2, 'cluster' => ['enable' => true, 'seeds' => ['127.0.0.1:6379']]], $redis) extends RedisConnection {
            public function __construct(
                ContainerInterface $container,
                Pool $pool,
                array $config,
                private readonly RedisCluster $mockRedis,
            ) {
                parent::__construct($container, $pool, $config);
            }

            public function getDatabase(): ?int
            {
                return $this->database;
            }

            protected function createRedisCluster(): RedisCluster
            {
                return $this->mockRedis;
            }
        };

        $this->assertNull($connection->getDatabase());
    }

    public function testRedisSelectZeroRestoresDefaultDbOnRelease()
    {
        $pool = $this->getRedisPool(['db' => 2]);
        $container = ApplicationContext::getContainer();
        $container->shouldReceive('make')->once()->with(RedisPool::class, ['name' => 'default'])->andReturn($pool);

        $redis = new HyperfRedis(new PoolFactory($container));
        try {
            $redis->select(0);

            $connection = Context::get('redis.connection.default');
            $this->assertInstanceOf(RedisConnectionStub::class, $connection);
            $this->assertSame(0, $connection->getDatabase());
            $this->assertSame(0, $connection->db);

            $connection->release();
            $this->assertNull($connection->getDatabase());
            $this->assertSame(2, $connection->db);
        } finally {
            Context::set('redis.connection.default', null);
        }
    }

    private function makeMockedRedisConnection(ContainerInterface $container, Pool $pool, array $config, Redis $redis): RedisConnection
    {
        return new class($container, $pool, $config, $redis) extends RedisConnection {
            public function __construct(
                ContainerInterface $container,
                Pool $pool,
                array $config,
                private readonly Redis $mockRedis,
            ) {
                parent::__construct($container, $pool, $config);
            }

            protected function createRedis(array $config): Redis
            {
                return $this->mockRedis;
            }
        };
    }

    private function getDefaultPoolConfig(array $overrides = [])
    {
        return [
            'host' => 'redis',
            'auth' => 'redis',
            'port' => 16379,
            'read_timeout' => 3.0,
            'reserved' => null,
            'retry_interval' => 5,
            'context' => [
                'stream' => ['cafile' => 'foo-cafile', 'verify_peer' => true],
            ],
            'pool' => [
                'min_connections' => 1,
                'max_connections' => 30,
                'connect_timeout' => 10.0,
                'wait_timeout' => 3.0,
                'heartbeat' => -1,
                'max_idle_time' => 1,
            ],
            'cluster' => [
                'enable' => false,
                'name' => null,
                'seeds' => [
                    '127.0.0.1:6379',
                ],
                'context' => [
                    'stream' => ['cafile' => 'foo-cafile', 'verify_peer' => true],
                ],
            ],
            'sentinel' => [
                'enable' => false,
            ],
        ] + $overrides;
    }

    private function getRedisPool(array $overrides = [])
    {
        $container = Mockery::mock(Container::class);
        $container->shouldReceive('get')->with(ConfigInterface::class)->andReturn(new Config([
            'redis' => [
                'default' => $this->getDefaultPoolConfig($overrides),
            ],
        ]));

        $frequency = Mockery::mock(LowFrequencyInterface::class);
        $frequency->shouldReceive('isLowFrequency')->andReturn(true);
        $container->shouldReceive('make')->with(Frequency::class, Mockery::any())->andReturn($frequency);
        $container->shouldReceive('make')->with(PoolOption::class, Mockery::any())->andReturnUsing(function ($class, $args) {
            return new PoolOption(...array_values($args));
        });
        $container->shouldReceive('make')->with(Channel::class, Mockery::any())->andReturnUsing(function ($class, $args) {
            return new Channel($args['size']);
        });

        $container->shouldReceive('has')->with(StdoutLoggerInterface::class)->andReturnFalse();
        $container->shouldReceive('has')->with(EventDispatcherInterface::class)->andReturnFalse();

        ApplicationContext::setContainer($container);

        return new RedisPoolStub($container, 'default');
    }
}
