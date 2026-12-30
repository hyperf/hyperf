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

namespace HyperfTest\Cache\Cases;

use DateInterval;
use Hyperf\Cache\CacheManager;
use Hyperf\Cache\Driver\KeyCollectorInterface;
use Hyperf\Cache\Driver\RedisDriver;
use Hyperf\Codec\Packer\PhpSerializerPacker;
use Hyperf\Config\Config;
use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Di\Container;
use Hyperf\Pool\Channel;
use Hyperf\Pool\LowFrequencyInterface;
use Hyperf\Pool\PoolOption;
use Hyperf\Redis\Frequency;
use Hyperf\Redis\Pool\PoolFactory;
use Hyperf\Redis\Pool\RedisPool;
use Hyperf\Redis\Redis;
use Hyperf\Redis\RedisFactory;
use Hyperf\Redis\RedisProxy;
use Hyperf\Support\Reflection\ClassInvoker;
use HyperfTest\Cache\Stub\Foo;
use HyperfTest\Cache\Stub\SerializeRedisDriver;
use Mockery;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 * @coversNothing
 */
#[CoversNothing]
class RedisDriverTest extends TestCase
{
    protected function tearDown(): void
    {
        $container = $this->getContainer();
        $driver = $container->get(CacheManager::class)->getDriver();
        $driver->clear();

        Mockery::close();
    }

    public function testSetAndGet()
    {
        $container = $this->getContainer();
        $driver = $container->get(CacheManager::class)->getDriver();

        $this->assertNull($driver->get('xxx', null));
        $this->assertTrue($driver->set('xxx', 'yyy'));
        $this->assertSame('yyy', $driver->get('xxx'));

        $id = uniqid();
        $obj = new Foo($id);
        $driver->set('xxx', $obj);
        $this->assertSame($id, $driver->get('xxx')->id);
    }

    public function testFetch()
    {
        $container = $this->getContainer();
        $driver = $container->get(CacheManager::class)->getDriver();

        [$bool, $result] = $driver->fetch('xxx');
        $this->assertFalse($bool);
        $this->assertNull($result);
    }

    public function testExpiredTime()
    {
        $container = $this->getContainer();
        $driver = $container->get(CacheManager::class)->getDriver();

        $driver->set('xxx', 'yyy', 1);
        [$bool, $result] = $driver->fetch('xxx');
        $this->assertTrue($bool);
        $this->assertSame('yyy', $result);

        $redis = $container->get(Redis::class);
        $this->assertSame(1, $redis->ttl('c:xxx'));

        $dv = new DateInterval('PT5S');
        $driver->set('xxx', 'yyy', $dv);
        $this->assertSame(5, $redis->ttl('c:xxx'));
    }

    public function testSerializeRedisCacheDriver()
    {
        $container = $this->getContainer();
        $driver = $container->get(CacheManager::class)->getDriver('serialize');

        $this->assertNull($driver->get('xxx', null));
        $this->assertTrue($driver->set('xxx', 'yyy'));
        $this->assertSame('yyy', $driver->get('xxx'));

        $id = uniqid();
        $obj = new Foo($id);
        $driver->set('xxx', $obj);
        $this->assertSame($id, $driver->get('xxx')->id);

        $redis = $container->get(RedisFactory::class)->get('serialize');
        $res = $redis->get('c:xxx');

        $redis = $container->get(RedisFactory::class)->get('default');
        $this->assertSame(unserialize($redis->get('c:xxx')), $res);
    }

    public function testDelete()
    {
        $container = $this->getContainer();
        $driver = $container->get(CacheManager::class)->getDriver();

        $driver->set('xxx', 'yyy');
        $driver->set('xxx2', 'yyy');
        $driver->set('xxx3', 'yyy');

        $driver->deleteMultiple(['xxx', 'xxx2']);

        $this->assertNull($driver->get('xxx'));
        $this->assertNotNull($driver->get('xxx3'));
    }

    public function testKeys()
    {
        $container = $this->getContainer();
        $driver = $container->get(CacheManager::class)->getDriver();

        $this->assertInstanceOf(KeyCollectorInterface::class, $driver);
        $collector = 'test:keys:' . uniqid();
        $driver->addKey($collector, '1');
        $driver->addKey($collector, '2');
        $this->assertSame(['1', '2'], $driver->keys($collector));

        $collector = 'test:keys:' . uniqid();
        $this->assertSame([], $driver->keys($collector));
    }

    public function testOptionsPool()
    {
        $container = $this->getContainer();
        $driver = $container->get(CacheManager::class)->getDriver();

        $redis = (new ClassInvoker($driver))->redis;
        $this->assertInstanceOf(RedisProxy::class, $redis);

        $this->assertSame('default', (new ClassInvoker($redis))->poolName);

        $driver = $container->get(CacheManager::class)->getDriver('default2');
        $redis = (new ClassInvoker($driver))->redis;
        $this->assertSame('serialize', (new ClassInvoker($redis))->poolName);
    }

    public function testClearAndClearPrefixWithRedisOptionPrefix()
    {
        $container = $this->getContainer();
        $driver = $container->get(CacheManager::class)->getDriver('prefix');
        $rawRedis = $container->get(RedisFactory::class)->get('db1_raw');
        $unrelatedKey = 'test_7058_other:test_7058_cache:group1:foo';

        try {
            $driver->set('group1:foo', 'v1');
            $driver->set('group1:test_7058_redis:bar', 'v2');
            $driver->set('group2:baz', 'v3');
            $rawRedis->set($unrelatedKey, 'keep');

            $this->assertSame('v1', $driver->get('group1:foo'));
            $this->assertSame('v2', $driver->get('group1:test_7058_redis:bar'));
            $this->assertSame('v3', $driver->get('group2:baz'));

            $this->assertTrue($driver->clearPrefix('group1:'));
            $this->assertNull($driver->get('group1:foo'));
            $this->assertNull($driver->get('group1:test_7058_redis:bar'));
            $this->assertSame('v3', $driver->get('group2:baz'));
            $this->assertSame('keep', $rawRedis->get($unrelatedKey));

            $this->assertTrue($driver->clear());
            $this->assertNull($driver->get('group2:baz'));
            $this->assertSame('keep', $rawRedis->get($unrelatedKey));
        } finally {
            $rawRedis->del(
                'test_7058_redis:test_7058_cache:group1:foo',
                'test_7058_redis:test_7058_cache:group1:test_7058_redis:bar',
                'test_7058_redis:test_7058_cache:group2:baz',
                $unrelatedKey
            );
        }
    }

    public function testClearAndClearPrefixWithRedisOptionPrefixAndScanPrefix()
    {
        if (! defined(\Redis::class . '::SCAN_PREFIX')) {
            $this->markTestSkipped('Redis::SCAN_PREFIX is not defined in this phpredis version.');
        }

        $container = $this->getContainer();
        $driver = $container->get(CacheManager::class)->getDriver('prefix_scan');
        $rawRedis = $container->get(RedisFactory::class)->get('db1_raw');
        $unrelatedKey = 'test_7058_other:test_7058_cache:group1:foo';

        try {
            $driver->set('group1:foo', 'v1');
            $driver->set('group1:test_7058_scan:bar', 'v2');
            $driver->set('group2:baz', 'v3');
            $rawRedis->set($unrelatedKey, 'keep');

            $this->assertTrue($driver->clearPrefix('group1:'));
            $this->assertNull($driver->get('group1:foo'));
            $this->assertNull($driver->get('group1:test_7058_scan:bar'));
            $this->assertSame('v3', $driver->get('group2:baz'));
            $this->assertSame('keep', $rawRedis->get($unrelatedKey));

            $this->assertTrue($driver->clear());
            $this->assertNull($driver->get('group2:baz'));
            $this->assertSame('keep', $rawRedis->get($unrelatedKey));
        } finally {
            $rawRedis->del(
                'test_7058_scan:test_7058_cache:group1:foo',
                'test_7058_scan:test_7058_cache:group1:test_7058_scan:bar',
                'test_7058_scan:test_7058_cache:group2:baz',
                $unrelatedKey
            );
        }
    }

    public function testClearWithRedisOptionPrefixAndScanBitmasks()
    {
        $container = $this->getContainer();
        $rawRedis = $container->get(RedisFactory::class)->get('db1_raw');

        // OPT_SCAN = SCAN_RETRY (bitmask 1, SCAN_PREFIX bit is off)
        $retryDriver = $container->get(CacheManager::class)->getDriver('prefix_retry');
        $hasScanPrefix = defined(\Redis::class . '::SCAN_PREFIX');
        $hasScanNoPrefix = defined(\Redis::class . '::SCAN_NOPREFIX');

        try {
            $retryDriver->set('foo', 'v1');
            $retryDriver->set('test_7058_retry:bar', 'v2');
            $this->assertTrue($retryDriver->clear());
            $this->assertNull($retryDriver->get('foo'));
            $this->assertNull($retryDriver->get('test_7058_retry:bar'));

            if ($hasScanPrefix) {
                // OPT_SCAN = SCAN_RETRY + SCAN_PREFIX (bitmask 3, SCAN_PREFIX bit is on)
                $retryAndScanDriver = $container->get(CacheManager::class)->getDriver('prefix_retry_and_scan');
                $retryAndScanDriver->getConnection()->setOption(\Redis::OPT_SCAN, \Redis::SCAN_PREFIX);
                $this->assertSame(
                    \Redis::SCAN_RETRY | \Redis::SCAN_PREFIX,
                    $retryAndScanDriver->getConnection()->getOption(\Redis::OPT_SCAN)
                );

                $retryAndScanDriver->set('foo', 'v1');
                $retryAndScanDriver->set('test_7058_retry_scan:bar', 'v2');
                $this->assertTrue($retryAndScanDriver->clear());
                $this->assertNull($retryAndScanDriver->get('foo'));
                $this->assertNull($retryAndScanDriver->get('test_7058_retry_scan:bar'));
            }

            if ($hasScanNoPrefix) {
                // OPT_SCAN = SCAN_NOPREFIX (bitmask 0, SCAN_PREFIX bit is off)
                $noPrefixScanDriver = $container->get(CacheManager::class)->getDriver('prefix_no_prefix_scan');
                $noPrefixScanDriver->set('foo', 'v1');
                $this->assertTrue($noPrefixScanDriver->clear());
                $this->assertNull($noPrefixScanDriver->get('foo'));
            }
        } finally {
            $rawRedis->del(
                'test_7058_retry:test_7058_cache:foo',
                'test_7058_retry:test_7058_cache:test_7058_retry:bar',
                'test_7058_retry_scan:test_7058_cache:foo',
                'test_7058_retry_scan:test_7058_cache:test_7058_retry_scan:bar',
                'test_7058_noprefix:test_7058_cache:foo'
            );
        }
    }

    public function testClearWithPrefixEdgeCases()
    {
        $container = $this->getContainer();
        $rawRedis = $container->get(RedisFactory::class)->get('db1_raw');
        $unrelatedKey = 'test_7058_unrelated:foo';

        try {
            // Redis prefix equals cache prefix (must only strip leading Redis prefix once)
            $sameDriver = $container->get(CacheManager::class)->getDriver('prefix_same');
            $sameDriver->set('foo', 'v1');
            $this->assertNotFalse($rawRedis->get('test_7058_same:test_7058_same:foo'));
            $this->assertTrue($sameDriver->clear());
            $this->assertNull($sameDriver->get('foo'));

            // Redis prefix is falsy non-empty string '0'
            $zeroDriver = $container->get(CacheManager::class)->getDriver('prefix_zero');
            $zeroDriver->set('foo', 'v1');
            $this->assertNotFalse($rawRedis->get('0test_7058_zero:foo'));
            $this->assertTrue($zeroDriver->clear());
            $this->assertNull($zeroDriver->get('foo'));

            // Redis prefix is empty string ''
            $emptyRedisDriver = $container->get(CacheManager::class)->getDriver('prefix_empty_redis');
            $emptyRedisDriver->set('group1:foo', 'v1');
            $emptyRedisDriver->set('group2:bar', 'v2');
            $this->assertTrue($emptyRedisDriver->clearPrefix('group1:'));
            $this->assertNull($emptyRedisDriver->get('group1:foo'));
            $this->assertSame('v2', $emptyRedisDriver->get('group2:bar'));
            $this->assertTrue($emptyRedisDriver->clear());
            $this->assertNull($emptyRedisDriver->get('group2:bar'));

            // Cache prefix is empty string '' while Redis prefix is non-empty
            $emptyCacheDriver = $container->get(CacheManager::class)->getDriver('prefix_empty_cache');
            $emptyCacheDriver->set('foo', 'v1');
            $rawRedis->set($unrelatedKey, 'keep');
            $this->assertTrue($emptyCacheDriver->clear());
            $this->assertNull($emptyCacheDriver->get('foo'));
            $this->assertSame('keep', $rawRedis->get($unrelatedKey));
        } finally {
            $rawRedis->del(
                'test_7058_same:test_7058_same:foo',
                '0test_7058_zero:foo',
                'test_7058_empty_redis:group1:foo',
                'test_7058_empty_redis:group2:bar',
                'test_7058_empty_cache:foo',
                $unrelatedKey
            );
        }
    }

    public function testClearPrefixDefensiveOptionAndKeyHandling()
    {
        // OPT_PREFIX returning false does not query OPT_SCAN and deletes keys directly
        $redisNoPrefix = Mockery::mock(RedisProxy::class);
        $redisNoPrefix->shouldReceive('getOption')->once()->with(\Redis::OPT_PREFIX)->andReturn(false);
        $redisNoPrefix->shouldNotReceive('getOption')->with(\Redis::OPT_SCAN);
        $redisNoPrefix->shouldReceive('scan')->once()->withArgs(function (&$iterator, $pattern, $count) {
            $iterator = 0;
            return $pattern === 'c:foo*' && $count === 10000;
        })->andReturn(['c:foo1']);
        $redisNoPrefix->shouldReceive('del')->once()->with('c:foo1')->andReturn(1);

        $redisFactory1 = Mockery::mock(RedisFactory::class);
        $redisFactory1->shouldReceive('get')->once()->with('default')->andReturn($redisNoPrefix);
        $container1 = Mockery::mock(Container::class);
        $container1->shouldReceive('get')->once()->with(PhpSerializerPacker::class)->andReturn(new PhpSerializerPacker());
        $container1->shouldReceive('get')->once()->with(RedisFactory::class)->andReturn($redisFactory1);

        $driver1 = new RedisDriver($container1, ['prefix' => 'c:']);
        $this->assertTrue($driver1->clearPrefix('foo'));

        // Out-of-scope or unprefixed keys returned from scan are skipped rather than passed to del()
        $redisWithPrefix = Mockery::mock(RedisProxy::class);
        $redisWithPrefix->shouldReceive('getOption')->once()->with(\Redis::OPT_PREFIX)->andReturn('p:');
        $redisWithPrefix->shouldReceive('getOption')->once()->with(\Redis::OPT_SCAN)->andReturn(0);
        $redisWithPrefix->shouldReceive('scan')->once()->withArgs(function (&$iterator, $pattern, $count) {
            $iterator = 0;
            return $pattern === 'p:c:foo*' && $count === 10000;
        })->andReturn(['p:c:foo:p:1', 'c:foo:unprefixed', 'p:other:c:foo:1']);
        $redisWithPrefix->shouldReceive('del')->once()->with('c:foo:p:1')->andReturn(1);

        $redisFactory2 = Mockery::mock(RedisFactory::class);
        $redisFactory2->shouldReceive('get')->once()->with('default')->andReturn($redisWithPrefix);
        $container2 = Mockery::mock(Container::class);
        $container2->shouldReceive('get')->once()->with(PhpSerializerPacker::class)->andReturn(new PhpSerializerPacker());
        $container2->shouldReceive('get')->once()->with(RedisFactory::class)->andReturn($redisFactory2);

        $driver2 = new RedisDriver($container2, ['prefix' => 'c:']);
        $this->assertTrue($driver2->clearPrefix('foo'));

        // When all scanned keys fail full target prefix validation, del() must not be called
        $redisAllFiltered = Mockery::mock(RedisProxy::class);
        $redisAllFiltered->shouldReceive('getOption')->once()->with(\Redis::OPT_PREFIX)->andReturn('p:');
        $redisAllFiltered->shouldReceive('getOption')->once()->with(\Redis::OPT_SCAN)->andReturn(0);
        $redisAllFiltered->shouldReceive('scan')->once()->withArgs(function (&$iterator, $pattern, $count) {
            $iterator = 0;
            return $pattern === 'p:c:foo*' && $count === 10000;
        })->andReturn(['c:foo:unprefixed', 'p:other:c:foo:1']);
        $redisAllFiltered->shouldNotReceive('del');

        $redisFactory3 = Mockery::mock(RedisFactory::class);
        $redisFactory3->shouldReceive('get')->once()->with('default')->andReturn($redisAllFiltered);
        $container3 = Mockery::mock(Container::class);
        $container3->shouldReceive('get')->once()->with(PhpSerializerPacker::class)->andReturn(new PhpSerializerPacker());
        $container3->shouldReceive('get')->once()->with(RedisFactory::class)->andReturn($redisFactory3);

        $driver3 = new RedisDriver($container3, ['prefix' => 'c:']);
        $this->assertTrue($driver3->clearPrefix('foo'));

        // rawCommand cursor pagination with glob OPT_PREFIX + SCAN_PREFIX skips out-of-scope keys and stops on cursor '0'
        if (defined(\Redis::class . '::SCAN_PREFIX')) {
            $redisRawScan = Mockery::mock(RedisProxy::class);
            $redisRawScan->shouldReceive('getOption')->once()->with(\Redis::OPT_PREFIX)->andReturn('[dev]:');
            $redisRawScan->shouldReceive('getOption')->once()->with(\Redis::OPT_SCAN)->andReturn(\Redis::SCAN_PREFIX);
            $redisRawScan->shouldNotReceive('scan');
            $redisRawScan->shouldReceive('rawCommand')->once()
                ->with('SCAN', '0', 'MATCH', '\[dev\]:c:foo*', 'COUNT', 10000)
                ->andReturn(['42', ['[dev]:c:foo1', '[dev]:other:c:foo2', 'd:c:foo3']]);
            $redisRawScan->shouldReceive('del')->once()->with('c:foo1')->andReturn(1);
            $redisRawScan->shouldReceive('rawCommand')->once()
                ->with('SCAN', '42', 'MATCH', '\[dev\]:c:foo*', 'COUNT', 10000)
                ->andReturn(['0', []]);

            $redisFactory4 = Mockery::mock(RedisFactory::class);
            $redisFactory4->shouldReceive('get')->once()->with('default')->andReturn($redisRawScan);
            $container4 = Mockery::mock(Container::class);
            $container4->shouldReceive('get')->once()->with(PhpSerializerPacker::class)->andReturn(new PhpSerializerPacker());
            $container4->shouldReceive('get')->once()->with(RedisFactory::class)->andReturn($redisFactory4);

            $driver4 = new RedisDriver($container4, ['prefix' => 'c:']);
            $this->assertTrue($driver4->clearPrefix('foo'));
        }
    }

    public function testClearAndClearPrefixWithGlobMetacharacters()
    {
        $container = $this->getContainer();
        $rawRedis = $container->get(RedisFactory::class)->get('db1_raw');
        $hasScanPrefix = defined(\Redis::class . '::SCAN_PREFIX');

        // 1. Redis OPT_PREFIX with '*' (both default scan and SCAN_PREFIX modes)
        $starStores = $hasScanPrefix ? ['prefix_glob_star', 'prefix_glob_star_scan'] : ['prefix_glob_star'];
        foreach ($starStores as $store) {
            $driver = $container->get(CacheManager::class)->getDriver($store);
            $unrelatedDataKey = 'test_7058_p*:data:test_7058_cache:baz';
            $unrelatedOtherPrefixKey = 'test_7058_pX:test_7058_cache:foo';
            try {
                $driver->set('foo', 'v1');
                $rawRedis->set($unrelatedDataKey, 'keep_data');
                $rawRedis->set($unrelatedOtherPrefixKey, 'keep_other');

                $this->assertTrue($driver->clear());
                $this->assertNull($driver->get('foo'));
                $this->assertSame('keep_data', $rawRedis->get($unrelatedDataKey));
                $this->assertSame('keep_other', $rawRedis->get($unrelatedOtherPrefixKey));
            } finally {
                $rawRedis->del(
                    'test_7058_p*:test_7058_cache:foo',
                    $unrelatedDataKey,
                    $unrelatedOtherPrefixKey
                );
            }
        }

        // 2. Redis OPT_PREFIX with '[dev]' (both default scan and SCAN_PREFIX modes)
        $bracketStores = $hasScanPrefix ? ['prefix_glob_bracket', 'prefix_glob_bracket_scan'] : ['prefix_glob_bracket'];
        foreach ($bracketStores as $store) {
            $driver = $container->get(CacheManager::class)->getDriver($store);
            $charClassKey = 'test_7058_d:test_7058_cache:bar';
            $nestedKey = 'test_7058_[dev]:d:test_7058_cache:bar';
            try {
                $driver->set('foo', 'v1');
                $rawRedis->set($charClassKey, 'keep_charclass');
                $rawRedis->set($nestedKey, 'keep_nested');

                $this->assertTrue($driver->clear());
                $this->assertNull($driver->get('foo'));
                $this->assertSame('keep_charclass', $rawRedis->get($charClassKey));
                $this->assertSame('keep_nested', $rawRedis->get($nestedKey));
            } finally {
                $rawRedis->del(
                    'test_7058_[dev]:test_7058_cache:foo',
                    $charClassKey,
                    $nestedKey
                );
            }
        }

        // 3. Redis OPT_PREFIX with '?' and '\' (both default scan and SCAN_PREFIX modes)
        $qmarkStores = $hasScanPrefix ? ['prefix_glob_qmark_backslash', 'prefix_glob_qmark_backslash_scan'] : ['prefix_glob_qmark_backslash'];
        foreach ($qmarkStores as $store) {
            $driver = $container->get(CacheManager::class)->getDriver($store);
            $similarKey = 'test_7058_qX\b:test_7058_cache:foo';
            $unescapedBackslashKey = 'test_7058_q?b:test_7058_cache:foo';
            try {
                $driver->set('foo', 'v1');
                $rawRedis->set($similarKey, 'keep_similar');
                $rawRedis->set($unescapedBackslashKey, 'keep_backslash');

                $this->assertTrue($driver->clear());
                $this->assertNull($driver->get('foo'));
                $this->assertSame('keep_similar', $rawRedis->get($similarKey));
                $this->assertSame('keep_backslash', $rawRedis->get($unescapedBackslashKey));
            } finally {
                $rawRedis->del(
                    'test_7058_q?\b:test_7058_cache:foo',
                    $similarKey,
                    $unescapedBackslashKey
                );
            }
        }

        // 4. Logical $prefix passed to clearPrefix() containing glob metacharacters
        $logicalStores = $hasScanPrefix ? ['prefix', 'prefix_scan'] : ['prefix'];
        foreach ($logicalStores as $store) {
            $driver = $container->get(CacheManager::class)->getDriver($store);
            try {
                $driver->set('g*[1]?\:target', 'v1');
                $driver->set('gXYZ1X\:keep', 'v2');
                $driver->set('g*1?\:keep', 'v3');

                $this->assertTrue($driver->clearPrefix('g*[1]?\:'));
                $this->assertNull($driver->get('g*[1]?\:target'));
                $this->assertSame('v2', $driver->get('gXYZ1X\:keep'));
                $this->assertSame('v3', $driver->get('g*1?\:keep'));
            } finally {
                $driver->deleteMultiple(['g*[1]?\:target', 'gXYZ1X\:keep', 'g*1?\:keep']);
            }
        }
    }

    protected function getContainer()
    {
        $container = Mockery::mock(Container::class);
        $config = new Config([
            'cache' => [
                'default' => 'default',
                'stores' => [
                    'default' => [
                        'driver' => RedisDriver::class,
                        'packer' => PhpSerializerPacker::class,
                        'prefix' => 'c:',
                    ],
                    'serialize' => [
                        'driver' => SerializeRedisDriver::class,
                        'packer' => PhpSerializerPacker::class,
                        'prefix' => 'c:',
                    ],
                    'default2' => [
                        'driver' => RedisDriver::class,
                        'packer' => PhpSerializerPacker::class,
                        'prefix' => 'c:',
                        'options' => [
                            'pool' => 'serialize',
                        ],
                    ],
                    'prefix' => [
                        'driver' => RedisDriver::class,
                        'packer' => PhpSerializerPacker::class,
                        'prefix' => 'test_7058_cache:',
                        'options' => [
                            'pool' => 'prefix',
                        ],
                    ],
                    'prefix_scan' => [
                        'driver' => RedisDriver::class,
                        'packer' => PhpSerializerPacker::class,
                        'prefix' => 'test_7058_cache:',
                        'options' => [
                            'pool' => 'prefix_scan',
                        ],
                    ],
                    'prefix_retry' => [
                        'driver' => RedisDriver::class,
                        'packer' => PhpSerializerPacker::class,
                        'prefix' => 'test_7058_cache:',
                        'options' => [
                            'pool' => 'prefix_retry',
                        ],
                    ],
                    'prefix_retry_and_scan' => [
                        'driver' => RedisDriver::class,
                        'packer' => PhpSerializerPacker::class,
                        'prefix' => 'test_7058_cache:',
                        'options' => [
                            'pool' => 'prefix_retry_and_scan',
                        ],
                    ],
                    'prefix_no_prefix_scan' => [
                        'driver' => RedisDriver::class,
                        'packer' => PhpSerializerPacker::class,
                        'prefix' => 'test_7058_cache:',
                        'options' => [
                            'pool' => 'prefix_no_prefix_scan',
                        ],
                    ],
                    'prefix_same' => [
                        'driver' => RedisDriver::class,
                        'packer' => PhpSerializerPacker::class,
                        'prefix' => 'test_7058_same:',
                        'options' => [
                            'pool' => 'prefix_same',
                        ],
                    ],
                    'prefix_zero' => [
                        'driver' => RedisDriver::class,
                        'packer' => PhpSerializerPacker::class,
                        'prefix' => 'test_7058_zero:',
                        'options' => [
                            'pool' => 'prefix_zero',
                        ],
                    ],
                    'prefix_empty_redis' => [
                        'driver' => RedisDriver::class,
                        'packer' => PhpSerializerPacker::class,
                        'prefix' => 'test_7058_empty_redis:',
                        'options' => [
                            'pool' => 'prefix_empty_redis',
                        ],
                    ],
                    'prefix_empty_cache' => [
                        'driver' => RedisDriver::class,
                        'packer' => PhpSerializerPacker::class,
                        'prefix' => '',
                        'options' => [
                            'pool' => 'prefix_empty_cache',
                        ],
                    ],
                    'prefix_glob_star' => [
                        'driver' => RedisDriver::class,
                        'packer' => PhpSerializerPacker::class,
                        'prefix' => 'test_7058_cache:',
                        'options' => [
                            'pool' => 'prefix_glob_star',
                        ],
                    ],
                    'prefix_glob_star_scan' => [
                        'driver' => RedisDriver::class,
                        'packer' => PhpSerializerPacker::class,
                        'prefix' => 'test_7058_cache:',
                        'options' => [
                            'pool' => 'prefix_glob_star_scan',
                        ],
                    ],
                    'prefix_glob_bracket' => [
                        'driver' => RedisDriver::class,
                        'packer' => PhpSerializerPacker::class,
                        'prefix' => 'test_7058_cache:',
                        'options' => [
                            'pool' => 'prefix_glob_bracket',
                        ],
                    ],
                    'prefix_glob_bracket_scan' => [
                        'driver' => RedisDriver::class,
                        'packer' => PhpSerializerPacker::class,
                        'prefix' => 'test_7058_cache:',
                        'options' => [
                            'pool' => 'prefix_glob_bracket_scan',
                        ],
                    ],
                    'prefix_glob_qmark_backslash' => [
                        'driver' => RedisDriver::class,
                        'packer' => PhpSerializerPacker::class,
                        'prefix' => 'test_7058_cache:',
                        'options' => [
                            'pool' => 'prefix_glob_qmark_backslash',
                        ],
                    ],
                    'prefix_glob_qmark_backslash_scan' => [
                        'driver' => RedisDriver::class,
                        'packer' => PhpSerializerPacker::class,
                        'prefix' => 'test_7058_cache:',
                        'options' => [
                            'pool' => 'prefix_glob_qmark_backslash_scan',
                        ],
                    ],
                ],
            ],
            'redis' => array_merge([
                'default' => $this->makeRedisPoolConfig(0),
                'serialize' => $this->makeRedisPoolConfig(0, [
                    \Redis::OPT_SERIALIZER => \Redis::SERIALIZER_PHP,
                ]),
                'db1_raw' => $this->makeRedisPoolConfig(1),
                'prefix' => $this->makeRedisPoolConfig(1, [
                    \Redis::OPT_PREFIX => 'test_7058_redis:',
                ]),
                'prefix_retry' => $this->makeRedisPoolConfig(1, [
                    \Redis::OPT_PREFIX => 'test_7058_retry:',
                    \Redis::OPT_SCAN => \Redis::SCAN_RETRY,
                ]),
                'prefix_retry_and_scan' => $this->makeRedisPoolConfig(1, [
                    \Redis::OPT_PREFIX => 'test_7058_retry_scan:',
                    \Redis::OPT_SCAN => \Redis::SCAN_RETRY,
                ], 1),
                'prefix_same' => $this->makeRedisPoolConfig(1, [
                    \Redis::OPT_PREFIX => 'test_7058_same:',
                ]),
                'prefix_zero' => $this->makeRedisPoolConfig(1, [
                    \Redis::OPT_PREFIX => '0',
                ]),
                'prefix_empty_redis' => $this->makeRedisPoolConfig(1, [
                    \Redis::OPT_PREFIX => '',
                ]),
                'prefix_empty_cache' => $this->makeRedisPoolConfig(1, [
                    \Redis::OPT_PREFIX => 'test_7058_empty_cache:',
                ]),
                'prefix_glob_star' => $this->makeRedisPoolConfig(1, [
                    \Redis::OPT_PREFIX => 'test_7058_p*:',
                ]),
                'prefix_glob_bracket' => $this->makeRedisPoolConfig(1, [
                    \Redis::OPT_PREFIX => 'test_7058_[dev]:',
                ]),
                'prefix_glob_qmark_backslash' => $this->makeRedisPoolConfig(1, [
                    \Redis::OPT_PREFIX => 'test_7058_q?\b:',
                ]),
            ], defined(\Redis::class . '::SCAN_PREFIX') ? [
                'prefix_scan' => $this->makeRedisPoolConfig(1, [
                    \Redis::OPT_PREFIX => 'test_7058_scan:',
                    \Redis::OPT_SCAN => \Redis::SCAN_PREFIX,
                ]),
                'prefix_glob_star_scan' => $this->makeRedisPoolConfig(1, [
                    \Redis::OPT_PREFIX => 'test_7058_p*:',
                    \Redis::OPT_SCAN => \Redis::SCAN_PREFIX,
                ]),
                'prefix_glob_bracket_scan' => $this->makeRedisPoolConfig(1, [
                    \Redis::OPT_PREFIX => 'test_7058_[dev]:',
                    \Redis::OPT_SCAN => \Redis::SCAN_PREFIX,
                ]),
                'prefix_glob_qmark_backslash_scan' => $this->makeRedisPoolConfig(1, [
                    \Redis::OPT_PREFIX => 'test_7058_q?\b:',
                    \Redis::OPT_SCAN => \Redis::SCAN_PREFIX,
                ]),
            ] : [], defined(\Redis::class . '::SCAN_NOPREFIX') ? [
                'prefix_no_prefix_scan' => $this->makeRedisPoolConfig(1, [
                    \Redis::OPT_PREFIX => 'test_7058_noprefix:',
                    \Redis::OPT_SCAN => \Redis::SCAN_NOPREFIX,
                ]),
            ] : []),
        ]);

        $container->shouldReceive('has')->with(StdoutLoggerInterface::class)->andReturnFalse();
        $container->shouldReceive('has')->with(EventDispatcherInterface::class)->andReturnFalse();

        $logger = Mockery::mock(StdoutLoggerInterface::class);
        $logger->shouldReceive(Mockery::any())->andReturn(null);
        $container->shouldReceive('get')->with(ConfigInterface::class)->andReturn($config);
        $container->shouldReceive('get')->with(CacheManager::class)->andReturn(new CacheManager($config, $logger));
        $container->shouldReceive('make')->with(RedisDriver::class, Mockery::any())->andReturnUsing(function ($class, $args) use ($container) {
            return new RedisDriver($container, $args['config']);
        });
        $container->shouldReceive('get')->with(PhpSerializerPacker::class)->andReturn(new PhpSerializerPacker());
        $frequency = Mockery::mock(LowFrequencyInterface::class);
        $frequency->shouldReceive('isLowFrequency')->andReturn(true);
        $container->shouldReceive('make')->with(Frequency::class, Mockery::any())->andReturn($frequency);
        $container->shouldReceive('make')->with(RedisPool::class, Mockery::any())->andReturnUsing(function ($class, $args) use ($container) {
            return new RedisPool($container, $args['name']);
        });
        $container->shouldReceive('make')->with(PoolOption::class, Mockery::any())->andReturnUsing(function ($class, $args) {
            return new PoolOption(...array_values($args));
        });
        $container->shouldReceive('make')->with(Channel::class, Mockery::any())->andReturnUsing(function ($class, $args) {
            return new Channel($args['size']);
        });

        $poolFactory = new PoolFactory($container);
        $container->shouldReceive('get')->with(Redis::class)->andReturn(new Redis($poolFactory));

        $container->shouldReceive('make')->with(RedisProxy::class, Mockery::any())->andReturnUsing(function ($_, $args) use ($poolFactory) {
            return new RedisProxy($poolFactory, $args['pool']);
        });
        $container->shouldReceive('get')->with(RedisFactory::class)->andReturnUsing(function () use ($config) {
            return new RedisFactory($config);
        });
        $container->shouldReceive('make')->with(SerializeRedisDriver::class, Mockery::any())->andReturnUsing(function ($_, $args) use ($container) {
            return new SerializeRedisDriver($container, $args['config']);
        });
        ApplicationContext::setContainer($container);

        return $container;
    }

    private function makeRedisPoolConfig(int $db, array $options = [], int $maxConnections = 10): array
    {
        $config = [
            'host' => 'localhost',
            'auth' => null,
            'port' => 6379,
            'db' => $db,
            'timeout' => 0.0,
            'reserved' => null,
            'retry_interval' => 0,
            'pool' => [
                'min_connections' => 1,
                'max_connections' => $maxConnections,
                'connect_timeout' => 10.0,
                'wait_timeout' => 3.0,
                'heartbeat' => -1,
                'max_idle_time' => 60,
            ],
        ];

        if ($options !== []) {
            $config['options'] = $options;
        }

        return $config;
    }
}
