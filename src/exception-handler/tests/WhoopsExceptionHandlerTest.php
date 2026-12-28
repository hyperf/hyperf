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

namespace HyperfTest\ExceptionHandler;

use ErrorException;
use Hyperf\Context\Context;
use Hyperf\Di\Aop\LineMapFixer;
use Hyperf\ExceptionHandler\Handler\WhoopsExceptionHandler;
use Hyperf\ExceptionHandler\Whoops\LineMapInspector;
use Hyperf\HttpMessage\Base\Response;
use Hyperf\HttpMessage\Server\Request;
use Hyperf\Nats\Exception;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

use function json_decode;

/**
 * @internal
 * @coversNothing
 */
#[CoversNothing]
class WhoopsExceptionHandlerTest extends TestCase
{
    public function testPlainTextWhoops()
    {
        Context::set(ServerRequestInterface::class, new Request('GET', '/'));
        $handler = new WhoopsExceptionHandler();
        $response = $handler->handle(new Exception(), new Response());
        $this->assertInstanceOf(ResponseInterface::class, $response);
        $this->assertEquals(500, $response->getStatusCode());
        $this->assertEquals('text/plain', $response->getHeader('Content-Type')[0]);
    }

    public function testHtmlWhoops()
    {
        $request = new Request('GET', '/');
        $request = $request->withHeader('accept', ['text/html,application/json,application/xml']);
        Context::set(ServerRequestInterface::class, $request);
        $handler = new WhoopsExceptionHandler();
        $response = $handler->handle(new Exception(), new Response());
        $this->assertInstanceOf(ResponseInterface::class, $response);
        $this->assertEquals(500, $response->getStatusCode());
        $this->assertEquals('text/html', $response->getHeader('Content-Type')[0]);
    }

    public function testJsonWhoops()
    {
        $request = new Request('GET', '/');
        $request = $request->withHeader('accept', ['application/json,application/xml']);
        Context::set(ServerRequestInterface::class, $request);
        $handler = new WhoopsExceptionHandler();
        $response = $handler->handle(new Exception(), new Response());
        $this->assertInstanceOf(ResponseInterface::class, $response);
        $this->assertEquals(500, $response->getStatusCode());
        $this->assertEquals('application/json', $response->getHeader('Content-Type')[0]);
        $arr = json_decode($response->getBody()->__toString(), true);
        $this->assertArrayHasKey('trace', $arr['error']);
    }

    public function testXmlWhoops()
    {
        $request = new Request('GET', '/');
        $request = $request->withHeader('accept', ['application/xml']);
        Context::set(ServerRequestInterface::class, $request);
        $handler = new WhoopsExceptionHandler();
        $response = $handler->handle(new Exception(), new Response());
        $this->assertInstanceOf(ResponseInterface::class, $response);
        $this->assertEquals(500, $response->getStatusCode());
        $this->assertEquals('application/xml', $response->getHeader('Content-Type')[0]);
    }

    public function testWhoopsResolvesInlineProxyLineMapAcrossFormats(): void
    {
        $directory = sys_get_temp_dir() . '/hyperf-whoops-line-map-' . uniqid();
        mkdir($directory);
        $proxyFile = $directory . '/App_WhoopsLineMapStub.proxy.php';
        $originFile = $directory . '/WhoopsLineMapStub.php';
        file_put_contents($originFile, "<?php\n" . str_repeat("// line\n", 40) . "throw new \\RuntimeException('line map');\n");
        $inlineMap = json_encode([
            'file' => $originFile,
            'ranges' => [[3, 3, 42, 42]],
        ], JSON_UNESCAPED_SLASHES);
        file_put_contents(
            $proxyFile,
            "<?php\n\n\$fn = static function (): void { throw new \\RuntimeException('line map'); };"
            . str_repeat("\n", 27)
            . "\$fn();\n"
            . LineMapFixer::LINE_MAP_PREFIX . $inlineMap . "\n"
        );

        try {
            require $proxyFile;
            $this->fail('The proxy fixture must throw an exception.');
        } catch (RuntimeException $exception) {
            $handler = new WhoopsExceptionHandler();

            // Plain text: mapped line 3 -> 42, unmapped line 30 must NOT become 420.
            Context::set(ServerRequestInterface::class, new Request('GET', '/'));
            $plainContent = (string) $handler->handle($exception, new Response())->getBody();
            $this->assertStringContainsString($originFile . ' on line 42', $plainContent);
            $this->assertStringContainsString($originFile . ':42', $plainContent);
            $this->assertStringContainsString($proxyFile . ':30', $plainContent);
            $this->assertStringNotContainsString(':420', $plainContent);

            // JSON: both top-level error.file/line and trace[0] must be mapped.
            $jsonReq = (new Request('GET', '/'))->withHeader('accept', ['application/json']);
            Context::set(ServerRequestInterface::class, $jsonReq);
            $jsonBody = json_decode((string) $handler->handle($exception, new Response())->getBody(), true);
            $this->assertSame($originFile, $jsonBody['error']['file']);
            $this->assertSame(42, $jsonBody['error']['line']);
            $this->assertSame($originFile, $jsonBody['error']['trace'][0]['file']);
            $this->assertSame(42, $jsonBody['error']['trace'][0]['line']);

            // XML: top-level <file> and <line> must be mapped.
            $xmlReq = (new Request('GET', '/'))->withHeader('accept', ['application/xml']);
            Context::set(ServerRequestInterface::class, $xmlReq);
            $xmlBody = (string) $handler->handle($exception, new Response())->getBody();
            $this->assertStringContainsString('<file>' . $originFile . '</file>', $xmlBody);
            $this->assertStringContainsString('<line>42</line>', $xmlBody);

            // Throwable itself must remain unmodified.
            $this->assertSame(realpath($proxyFile), $exception->getFile());
            $this->assertSame(3, $exception->getLine());
        } finally {
            LineMapFixer::clearCache();
            @unlink($proxyFile);
            @unlink($originFile);
            @rmdir($directory);
        }
    }

    public function testLineMapInspectorPreservesErrorHandlerFrameStripping(): void
    {
        $directory = sys_get_temp_dir() . '/hyperf-whoops-error-handler-' . uniqid();
        mkdir($directory);
        $proxyFile = $directory . '/App_ErrorHandlerStub.proxy.php';
        $originFile = $directory . '/ErrorHandlerStub.php';
        $inlineMap = json_encode([
            'file' => $originFile,
            'ranges' => [[3, 3, 55, 55]],
        ], JSON_UNESCAPED_SLASHES);
        file_put_contents(
            $proxyFile,
            "<?php\n\ntrigger_error('proxy notice', E_USER_NOTICE);\n"
            . LineMapFixer::LINE_MAP_PREFIX . $inlineMap . "\n"
        );

        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            require $proxyFile;
            $this->fail('The proxy fixture must trigger an ErrorException.');
        } catch (ErrorException $exception) {
            $inspector = new LineMapInspector($exception);
            $frames = $inspector->getFrames();

            $this->assertSame($originFile, $frames[0]->getFile());
            $this->assertSame(55, $frames[0]->getLine());
            // The error-handler frame should have been stripped by parent Inspector::getFrames()
            // before proxy mapping was applied.
            $this->assertNotSame(__FILE__, $frames[1]->getFile());
        } finally {
            restore_error_handler();
            LineMapFixer::clearCache();
            @unlink($proxyFile);
            @rmdir($directory);
        }
    }

    public function testWhoopsSkipsJsonReEncodingWhenNoProxyMappingApplies(): void
    {
        $request = (new Request('GET', '/'))->withHeader('accept', ['application/json']);
        Context::set(ServerRequestInterface::class, $request);
        $handler = new WhoopsExceptionHandler();
        $response = $handler->handle(new RuntimeException('plain message'), new Response());
        $body = (string) $response->getBody();

        $decoded = json_decode($body, true);
        $this->assertSame(__FILE__, $decoded['error']['file']);
        $this->assertSame('plain message', $decoded['error']['message']);
    }
}
