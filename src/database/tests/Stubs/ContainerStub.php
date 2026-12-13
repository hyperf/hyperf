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

namespace HyperfTest\Database\Stubs;

use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Database\Commands\ModelOption;
use Hyperf\Database\Connection;
use Hyperf\Database\ConnectionResolver;
use Hyperf\Database\ConnectionResolverInterface;
use Hyperf\Database\Connectors\ConnectionFactory;
use Hyperf\Database\Connectors\MySqlConnector;
use Hyperf\DbConnection\Db;
use Hyperf\Di\Container;
use Mockery;
use Psr\EventDispatcher\EventDispatcherInterface;
use ReflectionClass;

class ContainerStub
{
    /**
     * @var Connection[]
     */
    private static array $connections = [];

    public static function getContainer($callback = null)
    {
        // The dispatched events are stored in the Swoole channel, which is not visible
        // to the garbage collector, unset the dispatcher to break the cycle between
        // the connection and the channel, otherwise the PDO connections can not be released.
        foreach (self::$connections as $connection) {
            $connection->unsetEventDispatcher();
        }
        self::$connections = [];

        // Release the connections held by the garbage cycles of the previous tests,
        // otherwise the whole test suite may exhaust the MySQL max connections.
        gc_collect_cycles();

        $container = Mockery::mock(Container::class);
        ApplicationContext::setContainer($container);

        $container->shouldReceive('has')->andReturn(true);
        $container->shouldReceive('has')->with(StdoutLoggerInterface::class)->andReturnFalse();
        $container->shouldReceive('has')->with(EventDispatcherInterface::class)->andReturnFalse();
        $container->shouldReceive('get')->with('db.connector.mysql')->andReturn(new MySqlConnector());
        $container->shouldReceive('get')->with(Db::class)->andReturn(new Db($container));
        $connector = new ConnectionFactory($container);

        $dbConfig = [
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'database' => 'hyperf',
            'username' => 'root',
            'password' => '',
            'charset' => 'utf8',
            'collation' => 'utf8_unicode_ci',
            'prefix' => '',
        ];

        $connection = $connector->make($dbConfig);
        self::$connections[] = $connection;
        if (is_callable($callback)) {
            $callback($connection);
        }

        $resolver = new ConnectionResolver(['default' => $connection]);

        $container->shouldReceive('get')->with(ConnectionResolverInterface::class)->andReturn($resolver);

        return $container;
    }

    public static function getModelOption()
    {
        $option = new ModelOption();
        $option->setWithComments(false)
            ->setRefreshFillable(true)
            ->setForceCasts(true)
            ->setInheritance('Model')
            ->setPath(__DIR__ . '/../Stubs/Model')
            ->setPool('default')
            ->setPrefix('')
            ->setWithIde(false);
        return $option;
    }

    public static function unsetContainer()
    {
        $ref = new ReflectionClass(ApplicationContext::class);
        $c = $ref->getProperty('container');
        $c->setValue(null);
    }
}
