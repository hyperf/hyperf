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

use Hyperf\Codec\Json;
use Hyperf\Contract\ConfigInterface;
use Hyperf\HttpMessage\Server\Request as Psr7Request;
use Hyperf\HttpMessage\Uri\Uri;
use Hyperf\HttpServer\ResponseEmitter;
use Hyperf\Support\Filesystem\Filesystem;
use Hyperf\Swagger\HttpServer;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;

use function file_put_contents;
use function mkdir;
use function symlink;
use function sys_get_temp_dir;
use function uniqid;

/**
 * @internal
 * @coversNothing
 */
final class HttpServerTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/hyperf-swagger-http-' . uniqid('', true);
        self::assertTrue(mkdir($this->directory, 0777, true));
    }

    protected function tearDown(): void
    {
        if ($this->directory !== '') {
            (new Filesystem())->deleteDirectory($this->directory);
        }

        parent::tearDown();
    }

    public function testServesFileInsideJsonDirectory(): void
    {
        $jsonDir = $this->createJsonDirectory();
        file_put_contents($jsonDir . '/http.json', $content = '{"openapi":"3.0.0","info":{"title":"HTTP"}}');

        $response = $this->request($jsonDir, '/http.json');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json;charset=utf-8', $response->getHeaderLine('content-type'));
        self::assertSame($content, (string) $response->getBody());
    }

    public function testServesFileInSubDirectory(): void
    {
        $jsonDir = $this->createJsonDirectory();
        self::assertTrue(mkdir($jsonDir . '/admin', 0777, true));
        file_put_contents($jsonDir . '/admin/http.json', $content = '{"openapi":"3.0.0","info":{"title":"Admin"}}');

        self::assertSame($content, (string) $this->request($jsonDir, '/admin/http.json')->getBody());
    }

    public function testServesFileWhenJsonDirectoryHasTrailingSlash(): void
    {
        $jsonDir = $this->createJsonDirectory();
        file_put_contents($jsonDir . '/http.json', $content = '{"openapi":"3.0.0"}');

        self::assertSame($content, (string) $this->request($jsonDir . '/', '/http.json')->getBody());
    }

    public function testTraversalOutsideJsonDirectoryIsDenied(): void
    {
        $jsonDir = $this->createJsonDirectory();
        // Create real files outside json_dir, so the boundary check is exercised
        // instead of the "file does not exist" branch.
        file_put_contents($this->directory . '/storage/secret.json', 'STORAGE_SECRET');
        file_put_contents($this->directory . '/secret.json', 'TOP_SECRET');

        foreach (['/../secret.json', '/../../secret.json', '/etc/passwd', '//etc/passwd'] as $path) {
            $body = (string) $this->request($jsonDir, $path)->getBody();

            self::assertSame($this->defaultMetadata(), $body, $path);
            self::assertStringNotContainsString('SECRET', $body, $path);
        }
    }

    public function testSiblingDirectorySharingPrefixIsDenied(): void
    {
        $jsonDir = $this->createJsonDirectory();
        $sibling = $this->directory . '/storage/swagger-private';
        self::assertTrue(mkdir($sibling, 0777, true));
        file_put_contents($sibling . '/secret.json', 'TOP_SECRET');

        $body = (string) $this->request($jsonDir, '/../swagger-private/secret.json')->getBody();

        self::assertSame($this->defaultMetadata(), $body);
        self::assertStringNotContainsString('TOP_SECRET', $body);
    }

    public function testEncodedDotSegmentsAreNotDecoded(): void
    {
        $jsonDir = $this->createJsonDirectory();
        file_put_contents($this->directory . '/secret.json', 'TOP_SECRET');

        $body = (string) $this->request($jsonDir, '/%2e%2e/secret.json')->getBody();

        self::assertSame($this->defaultMetadata(), $body);
        self::assertStringNotContainsString('TOP_SECRET', $body);
    }

    public function testSymlinkPointingOutsideJsonDirectoryIsDenied(): void
    {
        $jsonDir = $this->createJsonDirectory();
        file_put_contents($this->directory . '/secret.json', 'TOP_SECRET');
        if (! @symlink($this->directory . '/secret.json', $jsonDir . '/escape.json')) {
            self::markTestSkipped('Symbolic links are not supported on this platform.');
        }

        $body = (string) $this->request($jsonDir, '/escape.json')->getBody();

        self::assertSame($this->defaultMetadata(), $body);
        self::assertStringNotContainsString('TOP_SECRET', $body);
    }

    public function testSymlinkInsideJsonDirectoryIsStillServed(): void
    {
        $jsonDir = $this->createJsonDirectory();
        file_put_contents($jsonDir . '/http.json', $content = '{"openapi":"3.0.0"}');
        if (! @symlink($jsonDir . '/http.json', $jsonDir . '/alias.json')) {
            self::markTestSkipped('Symbolic links are not supported on this platform.');
        }

        self::assertSame($content, (string) $this->request($jsonDir, '/alias.json')->getBody());
    }

    public function testJsonDirectoryItselfMayBeASymlink(): void
    {
        $jsonDir = $this->createJsonDirectory();
        file_put_contents($jsonDir . '/http.json', $content = '{"openapi":"3.0.0"}');
        $link = $this->directory . '/swagger-link';
        if (! @symlink($jsonDir, $link)) {
            self::markTestSkipped('Symbolic links are not supported on this platform.');
        }

        self::assertSame($content, (string) $this->request($link, '/http.json')->getBody());
    }

    public function testMissingJsonDirectoryFallsBackToDefaultMetadata(): void
    {
        $this->assertDefaultMetadata($this->request($this->directory . '/missing', '/http.json'));
    }

    public function testInvalidJsonDirectoryFallsBackToDefaultMetadata(): void
    {
        foreach ([null, '', []] as $jsonDir) {
            $this->assertDefaultMetadata($this->request($jsonDir, '/http.json'));
        }
    }

    private function createJsonDirectory(): string
    {
        $jsonDir = $this->directory . '/storage/swagger';
        self::assertTrue(mkdir($jsonDir, 0777, true));

        return $jsonDir;
    }

    private function request(mixed $jsonDir, string $path): ResponseInterface
    {
        $config = $this->createMock(ConfigInterface::class);
        $config->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'swagger'
                ? ['json_dir' => $jsonDir]
                : $default
        );

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->with(ConfigInterface::class)->willReturn($config);

        $emitted = null;
        $emitter = $this->createMock(ResponseEmitter::class);
        $emitter->expects(self::once())
            ->method('emit')
            ->willReturnCallback(static function (ResponseInterface $response) use (&$emitted): void {
                $emitted = $response;
            });

        // Mimic Request::getUriFromGlobals(), which sets the scheme (and thus an
        // authority) before applying the raw request path.
        $uri = (new Uri())->withScheme('http')->withPath($path);

        $server = new HttpServer($container, $emitter);
        $server->onRequest(new Psr7Request('GET', $uri), null);

        self::assertInstanceOf(ResponseInterface::class, $emitted);

        return $emitted;
    }

    private function assertDefaultMetadata(ResponseInterface $response): void
    {
        self::assertSame($this->defaultMetadata(), (string) $response->getBody());
    }

    private function defaultMetadata(): string
    {
        return Json::encode(['openapi' => '3.0.0']);
    }
}
