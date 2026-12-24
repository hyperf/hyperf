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

use Hyperf\Cache\Driver\SqliteDriver;
use Hyperf\Context\ApplicationContext;
use Hyperf\Coordinator\Constants;
use Hyperf\Coordinator\CoordinatorManager;
use Hyperf\Di\Container;
use Hyperf\Di\Definition\DefinitionSource;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[CoversNothing]
#[RequiresPhpExtension('pdo_sqlite')]
class SqliteDriverTest extends TestCase
{
    protected function tearDown(): void
    {
        CoordinatorManager::until(Constants::WORKER_EXIT)->resume();
        CoordinatorManager::clear(Constants::WORKER_EXIT);
    }

    public function testGetMultiple()
    {
        $driver = $this->getDriver(['prefix' => 'c:']);

        $driver->set('a', 1);
        $driver->set('b', ['x' => 2]);

        $this->assertSame(
            ['a' => 1, 'b' => ['x' => 2], 'c' => 'default'],
            $driver->getMultiple(['a', 'b', 'c'], 'default')
        );
    }

    public function testGetMultipleAfterSetMultiple()
    {
        $driver = $this->getDriver();

        $driver->setMultiple(['foo' => 'bar', 'baz' => null]);

        $this->assertSame(['foo' => 'bar', 'baz' => null, 'qux' => null], $driver->getMultiple(['foo', 'baz', 'qux']));
    }

    private function getDriver(array $config = []): SqliteDriver
    {
        $container = new Container(new DefinitionSource([]));
        ApplicationContext::setContainer($container);

        return new SqliteDriver($container, array_replace(['max_connections' => 1], $config));
    }
}
