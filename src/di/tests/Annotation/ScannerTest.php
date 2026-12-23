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

namespace HyperfTest\Di\Annotation;

use Composer\Autoload\ClassLoader;
use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\ContainerInterface;
use Hyperf\Di\Annotation\AnnotationCollector;
use Hyperf\Di\Annotation\AnnotationReader;
use Hyperf\Di\Annotation\ScanConfig;
use Hyperf\Di\Annotation\Scanner;
use Hyperf\Di\ReflectionManager;
use Hyperf\Di\ScanHandler\NullScanHandler;
use Hyperf\Support\Composer;
use Hyperf\Support\Filesystem\Filesystem;
use HyperfTest\Di\Stub\Aspect\Debug1Aspect;
use HyperfTest\Di\Stub\Aspect\Debug2Aspect;
use HyperfTest\Di\Stub\Aspect\Debug3Aspect;
use HyperfTest\Di\Stub\Collect\Annotation\ClassAnnotation;
use HyperfTest\Di\Stub\Collect\Annotation\ClassConstantAnnotation;
use HyperfTest\Di\Stub\Collect\Annotation\MethodAnnotation;
use HyperfTest\Di\Stub\Collect\Annotation\PropertyAnnotation;
use HyperfTest\Di\Stub\Collect\Foo;
use Mockery;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
#[CoversNothing]
class ScannerTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        ReflectionManager::clear();
        (fn () => self::$classLoader = null)->call(new Composer());
    }

    public function testPutCachePreservesTheSnapshotOfAnOpenReader(): void
    {
        $scanner = new Scanner(new ScanConfig(false, '/'), new NullScanHandler());
        $putCache = new ReflectionMethod($scanner, 'putCache');
        $dir = sys_get_temp_dir() . '/hyperf-scan-' . bin2hex(random_bytes(8));
        $path = $dir . '/scan.cache';
        $old = serialize([[], ['Foo' => 'old.php'], []]);
        $new = serialize([[], ['Foo' => 'new.php'], []]);

        try {
            $putCache->invoke($scanner, $path, $old);
            $reader = fopen($path, 'rb');
            $putCache->invoke($scanner, $path, $new);

            $this->assertSame($old, stream_get_contents($reader));
            $this->assertSame($new, file_get_contents($path));
            $this->assertSame(0666 & ~umask(), fileperms($path) & 0777);
        } finally {
            if (isset($reader) && is_resource($reader)) {
                fclose($reader);
            }
            (new Filesystem())->deleteDirectory($dir);
        }
    }

    #[TestWith(['put'])]
    #[TestWith(['move'])]
    public function testPutCacheKeepsThePreviousFileOnFailure(string $operation): void
    {
        $scanner = new Scanner(new ScanConfig(false, '/'), new NullScanHandler());
        $ref = new ReflectionClass($scanner);
        $filesystem = Mockery::mock(Filesystem::class)->makePartial();
        $ref->getProperty('filesystem')->setValue($scanner, $filesystem);
        if ($operation === 'put') {
            $filesystem->shouldReceive('put')->andReturnUsing(static fn ($path, $data) => file_put_contents($path, substr($data, 0, 1)));
        } else {
            $filesystem->shouldReceive('move')->andReturnFalse();
        }

        $dir = sys_get_temp_dir() . '/hyperf-scan-' . bin2hex(random_bytes(8));
        $path = $dir . '/scan.cache';
        mkdir($dir);
        file_put_contents($path, 'old');

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage($path);
            try {
                $ref->getMethod('putCache')->invoke($scanner, $path, 'new');
            } finally {
                $this->assertSame('old', file_get_contents($path));
                $this->assertSame(['.', '..', 'scan.cache'], scandir($dir));
            }
        } finally {
            $filesystem->deleteDirectory($dir);
        }
    }

    public function testGetChangedAspects()
    {
        $this->getContainer();

        $loader = Mockery::mock(ClassLoader::class);
        $loader->shouldReceive('findFile')->andReturnUsing(fn ($class) => $class);
        Composer::setLoader($loader);

        $scanner = new Scanner(new ScanConfig(false, '/'), new NullScanHandler());
        $ref = new ReflectionClass($scanner);
        $property = $ref->getProperty('filesystem');
        $property->setValue($scanner, $filesystem = Mockery::mock(Filesystem::class . '[lastModified]'));
        $times = [
            Debug1Aspect::class => 5,
            Debug2Aspect::class => 5,
            Debug3Aspect::class => 5,
        ];
        $filesystem->shouldReceive('lastModified')->andReturnUsing(function ($file) use (&$times) {
            return $times[$file];
        });

        $method = $ref->getMethod('getChangedAspects');

        $reader = new AnnotationReader();
        $scanner->collect($reader, ReflectionManager::reflectClass(Debug2Aspect::class));

        // Don't has aspects.cache or aspects changed.
        [$removed, $changed] = $method->invokeArgs($scanner, [[Debug1Aspect::class, Debug2Aspect::class, Debug3Aspect::class], 0]);
        $this->assertEmpty($removed);
        $this->assertEquals([Debug1Aspect::class, Debug2Aspect::class, Debug3Aspect::class], $changed);

        // Removed aspect, but the aspect has annotation @Aspect.
        [$removed, $changed] = $method->invokeArgs($scanner, [[Debug1Aspect::class, Debug3Aspect::class], 10]);
        $this->assertEmpty($removed);
        $this->assertEmpty($changed);

        // Removed aspect.
        [$removed, $changed] = $method->invokeArgs($scanner, [[Debug3Aspect::class], 10]);
        $this->assertEquals([Debug1Aspect::class], $removed);
        $this->assertEmpty($changed);

        $times[Debug3Aspect::class] = 20;

        // Changed aspect.
        [$removed, $changed] = $method->invokeArgs($scanner, [[Debug3Aspect::class], 10]);
        $this->assertEmpty($removed);
        $this->assertEquals([Debug3Aspect::class], $changed);
    }

    public function testCollect()
    {
        $scanner = new Scanner(new ScanConfig(false, '/'), new NullScanHandler());
        $reader = new AnnotationReader();
        $scanner->collect($reader, ReflectionManager::reflectClass(Foo::class));

        $classAnnotation = AnnotationCollector::getClassAnnotation(Foo::class, ClassAnnotation::class);
        $this->assertInstanceOf(ClassAnnotation::class, $classAnnotation);

        $methodAnnotation = AnnotationCollector::getClassMethodAnnotation(Foo::class, 'method')[MethodAnnotation::class];
        $this->assertInstanceOf(MethodAnnotation::class, $methodAnnotation);

        $propertyAnnotation = AnnotationCollector::getClassPropertyAnnotation(Foo::class, 'foo')[PropertyAnnotation::class];
        $this->assertInstanceOf(PropertyAnnotation::class, $propertyAnnotation);

        $classConstantAnnotation = AnnotationCollector::getClassConstantAnnotation(Foo::class, 'FOO')[ClassConstantAnnotation::class];
        $this->assertInstanceOf(ClassConstantAnnotation::class, $classConstantAnnotation);

        $result = AnnotationCollector::getClassesByAnnotation(ClassAnnotation::class);
        $this->assertSame([Foo::class => $classAnnotation], $result);

        $result = AnnotationCollector::getMethodsByAnnotation(MethodAnnotation::class);
        $this->assertSame([['class' => Foo::class, 'method' => 'method', 'annotation' => $methodAnnotation]], $result);

        $result = AnnotationCollector::getPropertiesByAnnotation(PropertyAnnotation::class);
        $this->assertSame([['class' => Foo::class, 'property' => 'foo', 'annotation' => $propertyAnnotation]], $result);

        $result = AnnotationCollector::getClassConstantsByAnnotation(ClassConstantAnnotation::class);
        $this->assertSame([['class' => Foo::class, 'constant' => 'FOO', 'annotation' => $classConstantAnnotation]], $result);
    }

    protected function getContainer(): ContainerInterface
    {
        $container = Mockery::mock(ContainerInterface::class);
        ApplicationContext::setContainer($container);
        return $container;
    }
}
