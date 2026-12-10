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

namespace HyperfTest\Swagger;

use Hyperf\Contract\ConfigInterface;
use Hyperf\Framework\Event\BootApplication;
use Hyperf\HttpServer\Router\DispatcherFactory;
use Hyperf\HttpServer\Router\RouteCollector;
use Hyperf\Swagger\Listener\BootSwaggerListener;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

use function array_key_exists;
use function end;

/**
 * @internal
 * @coversNothing
 */
final class BootSwaggerListenerTest extends TestCase
{
    public function testRegistersServerOnLocalhostByDefault(): void
    {
        $servers = $this->process([]);

        self::assertCount(1, $servers);
        self::assertSame('127.0.0.1', end($servers)['host']);
    }

    public function testRegistersServerOnConfiguredHost(): void
    {
        $servers = $this->process(['swagger.host' => '0.0.0.0']);

        self::assertCount(1, $servers);
        self::assertSame('0.0.0.0', end($servers)['host']);
    }

    private function process(array $configs): array
    {
        $servers = [];

        $config = $this->createMock(ConfigInterface::class);
        $config->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match (true) {
                array_key_exists($key, $configs) => $configs[$key],
                $key === 'swagger.enable' => true,
                $key === 'swagger.port' => 9500,
                $key === 'server.servers' => [],
                $key === 'swagger.auto_generate' => false,
                default => $default,
            }
        );
        $config->method('set')->willReturnCallback(
            static function (string $key, mixed $value) use (&$servers): void {
                if ($key === 'server.servers') {
                    $servers = $value;
                }
            }
        );

        $factory = $this->createMock(DispatcherFactory::class);
        $factory->method('getRouter')->willReturn($this->createMock(RouteCollector::class));

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(
            static fn (string $id): mixed => match ($id) {
                ConfigInterface::class => $config,
                DispatcherFactory::class => $factory,
                default => null,
            }
        );

        (new BootSwaggerListener($container))->process(new BootApplication());

        return $servers;
    }
}
