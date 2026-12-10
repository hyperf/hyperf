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

namespace Hyperf\Swagger;

use Hyperf\Codec\Json;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\OnRequestInterface;
use Hyperf\Engine\Http\Stream;
use Hyperf\HttpMessage\Server\Request as Psr7Request;
use Hyperf\HttpMessage\Server\Response;
use Hyperf\HttpServer\ResponseEmitter;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

class HttpServer implements OnRequestInterface
{
    protected array $metadata = [];

    protected array $config = [
        'enable' => false,
        'host' => '127.0.0.1',
        'port' => 9500,
        'json_dir' => BASE_PATH . '/storage/swagger',
        'html' => null,
        'url' => '/swagger',
        'auto_generate' => false,
        'scan' => [
            'paths' => null,
        ],
    ];

    public function __construct(protected ContainerInterface $container, protected ResponseEmitter $emitter)
    {
        $this->config = array_merge($this->config, $this->container->get(ConfigInterface::class)->get('swagger', []));
    }

    public function onRequest($request, $response): void
    {
        try {
            if ($request instanceof ServerRequestInterface) {
                $psr7Request = $request;
            } else {
                $psr7Request = Psr7Request::loadFromSwooleRequest($request);
            }

            $path = $psr7Request->getUri()->getPath();
            if ($path === $this->config['url']) {
                $stream = new Stream($this->getHtml());
                $contentType = 'text/html;charset=utf-8';
            } else {
                $stream = new Stream($this->getMetadata($path));
                $contentType = 'application/json;charset=utf-8';
            }

            $psrResponse = (new Response())->setBody($stream)->setHeader('content-type', $contentType);

            $this->emitter->emit($psrResponse, $response);
        } catch (Throwable) {
            $this->emitter->emit(
                (new Response())
                    ->setBody(new Stream('Server Error'))
                    ->setHeader('content-type', 'text/html;charset=utf-8'),
                $response
            );
        }
    }

    protected function getMetadata(string $path): string
    {
        $jsonDir = $this->config['json_dir'];
        if (! is_string($jsonDir) || $jsonDir === '') {
            // JSON documents are disabled, only YAML documents are generated.
            return $this->getDefaultMetadata();
        }

        $file = $this->resolveMetadataFile($jsonDir, $path);
        if ($file === null) {
            return $this->getDefaultMetadata();
        }

        if (isset($this->metadata[$file])) {
            return $this->metadata[$file];
        }

        $metadata = file_get_contents($file);
        if ($metadata === false) {
            return $this->getDefaultMetadata();
        }

        return $this->metadata[$file] = $metadata;
    }

    protected function getHtml(): string
    {
        if (! empty($this->config['html'])) {
            return $this->config['html'];
        }

        return <<<'HTML'
<!DOCTYPE html>
<html lang="en">
  <head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta
      name="description"
      content="SwaggerUI"
    />
    <title>SwaggerUI</title>
    <link rel="stylesheet" href="https://unpkg.hyperf.wiki/swagger-ui-dist@4.5.0/swagger-ui.css" />
  </head>
  <body>
  <div id="swagger-ui"></div>
  <script src="https://unpkg.hyperf.wiki/swagger-ui-dist@4.5.0/swagger-ui-bundle.js" crossorigin></script>
  <script src="https://unpkg.hyperf.wiki/swagger-ui-dist@4.5.0/swagger-ui-standalone-preset.js" crossorigin></script>
  <script>
    window.onload = () => {
      window.ui = SwaggerUIBundle({
        url: GetQueryString("search"),
        dom_id: '#swagger-ui',
        presets: [
          SwaggerUIBundle.presets.apis,
          SwaggerUIStandalonePreset
        ],
        layout: "StandaloneLayout",
      });
    };
    function GetQueryString(name) {
      var reg = new RegExp("(^|&)" + name + "=([^&]*)(&|$)", "i");
      var r = window.location.search.substr(1).match(reg); //获取url中"?"符后的字符串并正则匹配
      var context = "";
      if (r != null)
        context = decodeURIComponent(r[2]);
      reg = null;
      r = null;
      return context == null || context == "" || context == "undefined" ? "/http.json" : context;
    }
  </script>
  </body>
</html>
HTML;
    }

    private function resolveMetadataFile(string $jsonDir, string $path): ?string
    {
        $jsonDir = realpath($jsonDir);
        if ($jsonDir === false) {
            return null;
        }

        // Do not urldecode the path: PHP filesystem functions do not decode
        // percent-encoded characters either, and realpath() below canonicalizes
        // ".", ".." and symlinks before the directory boundary check.
        $relativePath = ltrim($path, '/\\');
        if ($relativePath === '' || str_contains($relativePath, "\0")) {
            return null;
        }

        $file = realpath($jsonDir . DIRECTORY_SEPARATOR . $relativePath);
        if ($file === false || ! is_file($file)) {
            return null;
        }

        return $this->isPathWithin($file, $jsonDir) ? $file : null;
    }

    private function isPathWithin(string $path, string $directory): bool
    {
        if ($path === $directory) {
            return false;
        }

        $prefix = $directory;
        if (! str_ends_with($prefix, DIRECTORY_SEPARATOR)) {
            $prefix .= DIRECTORY_SEPARATOR;
        }

        return str_starts_with($path, $prefix);
    }

    private function getDefaultMetadata(): string
    {
        return Json::encode([
            'openapi' => '3.0.0',
        ]);
    }
}
