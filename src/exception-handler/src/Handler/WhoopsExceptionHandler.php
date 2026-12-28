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

namespace Hyperf\ExceptionHandler\Handler;

use Hyperf\Context\Context;
use Hyperf\Context\RequestContext;
use Hyperf\Contract\SessionInterface;
use Hyperf\ExceptionHandler\ExceptionHandler;
use Hyperf\ExceptionHandler\Whoops\LineMapInspectorFactory;
use Hyperf\HttpMessage\Stream\SwooleStream;
use Hyperf\Stringable\Str;
use Swow\Psr7\Message\ResponsePlusInterface;
use Throwable;
use Whoops\Handler\JsonResponseHandler;
use Whoops\Handler\PlainTextHandler;
use Whoops\Handler\PrettyPageHandler;
use Whoops\Handler\XmlResponseHandler;
use Whoops\Inspector\InspectorFactoryInterface;
use Whoops\Run;
use Whoops\RunInterface;

use function Hyperf\Support\env;

class WhoopsExceptionHandler extends ExceptionHandler
{
    protected static array $preference = [
        'text/html' => PrettyPageHandler::class,
        'application/json' => JsonResponseHandler::class,
        'application/xml' => XmlResponseHandler::class,
    ];

    public function handle(Throwable $throwable, ResponsePlusInterface $response)
    {
        $whoops = new Run();
        if (method_exists($whoops, 'setInspectorFactory') && interface_exists(InspectorFactoryInterface::class)) {
            $whoops->setInspectorFactory(new LineMapInspectorFactory());
        }
        [$handler, $contentType] = $this->negotiateHandler();

        $whoops->pushHandler($handler);
        $whoops->allowQuit(false);
        ob_start();
        $whoops->{RunInterface::EXCEPTION_HANDLER}($throwable);
        $content = $this->formatContent($throwable, (string) ob_get_clean(), $contentType);
        return $response
            ->setStatus(500)
            ->addHeader('Content-Type', $contentType)
            ->setBody(new SwooleStream($content));
    }

    public function isValid(Throwable $throwable): bool
    {
        return env('APP_ENV') !== 'prod' && class_exists(Run::class);
    }

    protected function formatContent(Throwable $throwable, string $content, string $contentType): string
    {
        $lineMapFixer = 'Hyperf\Di\Aop\LineMapFixer';
        if (! class_exists($lineMapFixer)) {
            return $content;
        }

        if ($contentType === 'application/json' || $contentType === 'application/xml') {
            $location = $lineMapFixer::resolveLocation($throwable->getFile(), $throwable->getLine());
            $locationChanged = $location['file'] !== $throwable->getFile() || $location['line'] !== $throwable->getLine();
            $formattedMessage = $lineMapFixer::formatText($throwable, $throwable->getMessage());
            $messageChanged = $formattedMessage !== $throwable->getMessage();

            if (! $locationChanged && ! $messageChanged) {
                return $content;
            }

            if ($contentType === 'application/json') {
                $data = json_decode($content, true);
                if (is_array($data) && is_array($data['error'] ?? null)) {
                    if ($locationChanged && ($data['error']['file'] ?? null) === $throwable->getFile() && ($data['error']['line'] ?? null) === $throwable->getLine()) {
                        $data['error']['file'] = $location['file'];
                        $data['error']['line'] = $location['line'];
                    }
                    if ($messageChanged && is_string($data['error']['message'] ?? null)) {
                        $data['error']['message'] = $lineMapFixer::formatText($throwable, $data['error']['message']);
                    }
                    $encoded = json_encode($data, defined('JSON_PARTIAL_OUTPUT_ON_ERROR') ? JSON_PARTIAL_OUTPUT_ON_ERROR : 0);
                    if (is_string($encoded)) {
                        return $encoded;
                    }
                }
                return $content;
            }

            if (function_exists('simplexml_load_string')) {
                $xml = @simplexml_load_string($content);
                if ($xml !== false && isset($xml->error)) {
                    if ($locationChanged && (string) $xml->error->file === $throwable->getFile() && (int) $xml->error->line === $throwable->getLine()) {
                        $xml->error->file = $location['file'];
                        $xml->error->line = (string) $location['line'];
                    }
                    if ($messageChanged && isset($xml->error->message)) {
                        $xml->error->message = $lineMapFixer::formatText($throwable, (string) $xml->error->message);
                    }
                    $formatted = $xml->asXML();
                    if (is_string($formatted)) {
                        return $formatted;
                    }
                }
            }
            return $content;
        }

        return $lineMapFixer::formatText($throwable, $content);
    }

    protected function negotiateHandler()
    {
        $request = RequestContext::get();
        $accepts = $request->getHeaderLine('accept');
        foreach (self::$preference as $contentType => $handler) {
            if (Str::contains($accepts, $contentType)) {
                return [$this->setupHandler(new $handler()), $contentType];
            }
        }
        return [new PlainTextHandler(), 'text/plain'];
    }

    protected function setupHandler($handler)
    {
        if ($handler instanceof PrettyPageHandler) {
            $handler->handleUnconditionally(true);

            if (defined('BASE_PATH')) {
                $handler->setApplicationRootPath(BASE_PATH);
            }

            $request = RequestContext::get();
            $handler->addDataTableCallback('PSR7 Query', [$request, 'getQueryParams']);
            $handler->addDataTableCallback('PSR7 Post', [$request, 'getParsedBody']);
            $handler->addDataTableCallback('PSR7 Server', [$request, 'getServerParams']);
            $handler->addDataTableCallback('PSR7 Cookie', [$request, 'getCookieParams']);
            $handler->addDataTableCallback('PSR7 File', [$request, 'getUploadedFiles']);
            $handler->addDataTableCallback('PSR7 Attribute', [$request, 'getAttributes']);

            $session = Context::get(SessionInterface::class);
            if ($session) {
                $handler->addDataTableCallback('Hyperf Session', [$session, 'all']);
            }
        } elseif ($handler instanceof JsonResponseHandler) {
            $handler->addTraceToOutput(true);
        }

        return $handler;
    }
}
