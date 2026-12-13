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
use Hyperf\Di\Annotation\AnnotationCollector;
use Hyperf\Di\Annotation\AnnotationReader;
use Hyperf\Swagger\Annotation\QueryParameter;
use Hyperf\Swagger\ConfigProvider;
use Hyperf\Swagger\Generator;
use Hyperf\Swagger\Listener\BootSwaggerListener;
use HyperfTest\Swagger\Stub\ExampleController;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

use function file_get_contents;
use function json_decode;
use function sys_get_temp_dir;
use function uniqid;

/**
 * @internal
 */
#[CoversNothing]
final class GeneratorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $reader = new AnnotationReader();
        $class = new ReflectionClass(ExampleController::class);
        foreach ($reader->getClassAnnotations($class) as $annotation) {
            AnnotationCollector::collectClass($class->getName(), get_class($annotation), $annotation);
        }
        foreach ($class->getMethods() as $method) {
            foreach ($reader->getMethodAnnotations($method) as $annotation) {
                AnnotationCollector::collectMethod($class->getName(), $method->getName(), get_class($annotation), $annotation);
            }
        }
    }

    public function testConfigProviderRegistersListener(): void
    {
        $provider = new ConfigProvider();
        $config = $provider();

        self::assertContains(BootSwaggerListener::class, $config['listeners']);
    }

    public function testQueryParameterKeepsVendorExtensions(): void
    {
        $parameter = new QueryParameter(name: 'name', x: ['custom' => 'value']);

        self::assertSame(['custom' => 'value'], $parameter->x);
    }

    public function testGeneratesJsonAndYaml(): void
    {
        $directory = $this->createDirectory();
        (new Generator($this->createConfig($directory . '/json', $directory . '/yaml')))->generate();

        $json = $directory . '/json/http.json';
        $yaml = $directory . '/yaml/http.yaml';
        self::assertFileExists($json);
        self::assertFileExists($yaml);
        $document = json_decode(file_get_contents($json), true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('/hyperf/example/index', $document['paths']);
        self::assertStringContainsString('openapi:', file_get_contents($yaml));
        self::assertStringContainsString('/hyperf/example/json:', file_get_contents($yaml));
    }

    public function testGeneratesYamlOnlyWhenJsonDirectoryIsDisabled(): void
    {
        $directory = $this->createDirectory();
        (new Generator($this->createConfig(null, $directory . '/yaml')))->generate();

        self::assertFileDoesNotExist($directory . '/json/http.json');
        self::assertFileExists($directory . '/yaml/http.yaml');
    }

    private function createConfig(?string $jsonDir, ?string $yamlDir): ConfigInterface
    {
        $config = $this->createMock(ConfigInterface::class);
        $config->method('get')->willReturnCallback(static function (string $key, mixed $default = null) use ($jsonDir, $yamlDir): mixed {
            return match ($key) {
                'swagger.scan.paths' => [dirname(__DIR__) . '/tests/Stub'],
                'annotations.scan.paths' => [],
                'swagger.processors' => [],
                'swagger.server' => [
                    'http' => [
                        'servers' => [['url' => 'http://127.0.0.1:9501']],
                        'info' => ['title' => 'Swagger compatibility test', 'version' => '1.0.0'],
                    ],
                ],
                'swagger.json_dir' => $jsonDir,
                'swagger.yaml_dir' => $yamlDir,
                default => $default,
            };
        });

        return $config;
    }

    private function createDirectory(): string
    {
        return sys_get_temp_dir() . '/hyperf-swagger-' . uniqid('', true);
    }
}
