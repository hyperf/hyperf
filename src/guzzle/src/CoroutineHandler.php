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

namespace Hyperf\Guzzle;

use Exception;
use GuzzleHttp;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7;
use GuzzleHttp\Psr7\Stream as Psr7Stream;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\RequestOptions;
use GuzzleHttp\TransferStats;
use Hyperf\Engine\Constant;
use Hyperf\Engine\Exception\HttpClientException;
use Hyperf\Engine\Http\Client;
use Hyperf\Engine\Http\RawResponse;
use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;
use Throwable;

/**
 * Http handler that uses Swoole/Swow Coroutine as a transport layer.
 */
class CoroutineHandler
{
    /**
     * Request bodies smaller than this (or without a readable file source) are sent as a string.
     */
    protected const STREAM_BODY_THRESHOLD = 1024 * 1024;

    /**
     * @see Uri::$defaultPorts
     */
    private static array $defaultPorts = [
        'http' => 80,
        'https' => 443,
    ];

    /**
     * @return PromiseInterface
     */
    public function __invoke(RequestInterface $request, array $options)
    {
        $uri = $request->getUri();
        $host = $uri->getHost();
        $port = $this->getPort($uri);
        $ssl = $uri->getScheme() === 'https';
        $path = $uri->getPath();
        $query = $uri->getQuery();

        if (empty($path)) {
            $path = '/';
        }
        if ($query !== '') {
            $path .= '?' . $query;
        }

        $client = $this->makeClient($host, $port, $ssl);

        // Init Headers
        $headers = $this->initHeaders($request, $options);
        // Init Settings
        $settings = $this->getSettings($request, $options);
        if (! empty($settings)) {
            $client->set($settings);
        }

        $ms = microtime(true);

        try {
            $raw = $this->sendRequest($client, $request, $path, $headers);
        } catch (Exception $exception) {
            $message = sprintf('Failed to connecting to %s port %s, %s', $host, $port, $exception->getMessage());
            $exception = new ConnectException($message, $request, null, [
                'errCode' => $exception->getCode(),
            ]);
            return Create::rejectionFor($exception);
        }

        $response = $this->getResponse($raw, $request, $options, microtime(true) - $ms);

        return new FulfilledPromise($response);
    }

    protected function makeClient(string $host, int $port, bool $ssl): Client
    {
        return new Client($host, $port, $ssl);
    }

    protected function sendRequest(Client $client, RequestInterface $request, string $path, array $headers): RawResponse
    {
        $body = $request->getBody();
        $source = $this->createStreamBodySource($body);
        if ($source === null) {
            return $client->request($request->getMethod(), $path, $headers, (string) $body);
        }

        [$resource, $length] = $source;
        try {
            return $this->requestWithStreamBody($client, $request, $path, $headers, $resource, $length);
        } finally {
            fclose($resource);
        }
    }

    /**
     * Create a new file handle for a file-backed request body so that it can be streamed.
     *
     * PSR-7 streams do not expose the underlying resource, and detaching it would break the
     * rewind behavior required by Guzzle's redirect and retry middlewares. Reopening the file
     * keeps the original stream untouched.
     *
     * The body is sent from the beginning of the file, matching Guzzle's cURL handler and the
     * string fallback, which rewinds seekable streams before reading them.
     *
     * @return null|array{0: resource, 1: int}
     */
    protected function createStreamBodySource(StreamInterface $body): ?array
    {
        if (! $this->supportsStreamBody() || ! $body instanceof Psr7Stream || ! $body->isSeekable()) {
            return null;
        }

        try {
            $size = $body->getSize();
            if ($size === null || $size < static::STREAM_BODY_THRESHOLD) {
                return null;
            }

            $uri = $body->getMetadata('uri');
            if (! is_string($uri) || $uri === '') {
                return null;
            }

            $path = realpath($uri);
            if ($path === false || ! is_file($path) || ! is_readable($path)) {
                return null;
            }

            $resource = @fopen($path, 'rb');
            if ($resource === false) {
                return null;
            }

            $stat = fstat($resource);
            if ($stat === false || $stat['size'] < static::STREAM_BODY_THRESHOLD) {
                fclose($resource);
                return null;
            }

            return [$resource, $stat['size']];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Whether the installed engine supports streaming raw request bodies.
     *
     * Client::setData() accepts a stream resource with an explicit length since Swoole 6.3,
     * and the Swow engine does not implement setData() at all.
     */
    protected function supportsStreamBody(): bool
    {
        return match (Constant::ENGINE) {
            'Swoole' => version_compare(SWOOLE_VERSION, '6.3.0', '>='),
            default => false,
        };
    }

    /**
     * @param resource $resource
     */
    protected function requestWithStreamBody(
        Client $client,
        RequestInterface $request,
        string $path,
        array $headers,
        $resource,
        int $length
    ): RawResponse {
        $client->setMethod($request->getMethod());
        /* @phpstan-ignore-next-line The second parameter was added in Swoole 6.3. */
        $client->setData($resource, $length);
        $client->setHeaders($this->encodeHeaders($headers));
        $client->execute($path);

        if ($client->errCode !== 0) {
            throw new HttpClientException($client->errMsg, $client->errCode);
        }

        return new RawResponse(
            $client->statusCode,
            $this->decodeHeaders($client),
            (string) $client->body,
            '1.1'
        );
    }

    /**
     * @param string[][] $headers
     * @return string[]
     */
    protected function encodeHeaders(array $headers): array
    {
        $result = [];
        foreach ($headers as $name => $value) {
            $result[$name] = is_array($value) ? implode(',', $value) : $value;
        }
        return $result;
    }

    /**
     * @return string[][]
     */
    protected function decodeHeaders(Client $client): array
    {
        $result = [];
        foreach ((array) $client->headers as $name => $header) {
            $result[$name] = is_array($header) ? $header : [$header];
        }
        if ($client->set_cookie_headers) {
            $result['set-cookie'] = $client->set_cookie_headers;
        }
        return $result;
    }

    protected function initHeaders(RequestInterface $request, array $options): array
    {
        $headers = $request->getHeaders();
        $userInfo = $request->getUri()->getUserInfo();
        if ($userInfo) {
            $headers['Authorization'] = sprintf('Basic %s', base64_encode($userInfo));
        }

        return $this->rewriteHeaders($headers);
    }

    protected function rewriteHeaders(array $headers): array
    {
        // Unknown reason, Content-Length will cause 400 some time.
        // Expect header is not supported by \Swoole\Coroutine\Http\Client.
        unset($headers['Content-Length'], $headers['Expect']);
        return $headers;
    }

    protected function getSettings(RequestInterface $request, array $options): array
    {
        $settings = [];
        if (isset($options['delay']) && $options['delay'] > 0) {
            usleep(intval($options['delay'] * 1000));
        }

        // 验证服务端证书
        if (isset($options['verify'])) {
            $settings['ssl_verify_peer'] = false;
            if ($options['verify'] !== false) {
                $settings['ssl_verify_peer'] = true;
                $settings['ssl_allow_self_signed'] = true;
                $settings['ssl_host_name'] = $request->getUri()->getHost();
                if (is_string($options['verify'])) {
                    // Throw an error if the file/folder/link path is not valid or doesn't exist.
                    if (! file_exists($options['verify'])) {
                        throw new InvalidArgumentException("SSL CA bundle not found: {$options['verify']}");
                    }
                    // If it's a directory or a link to a directory use CURLOPT_CAPATH.
                    // If not, it's probably a file, or a link to a file, so use CURLOPT_CAINFO.
                    if (is_dir($options['verify'])
                        || (is_link($options['verify']) && is_dir(readlink($options['verify'])))) {
                        $settings['ssl_capath'] = $options['verify'];
                    } else {
                        $settings['ssl_cafile'] = $options['verify'];
                    }
                }
            }
        }

        // 超时
        if (isset($options['timeout']) && $options['timeout'] > 0) {
            $settings['timeout'] = $options['timeout'];
        }

        // Proxy
        if (! empty($options['proxy'])) {
            $uri = null;
            if (is_array($options['proxy'])) {
                $scheme = $request->getUri()->getScheme();
                if (isset($options['proxy'][$scheme])) {
                    $host = $request->getUri()->getHost();
                    if (! isset($options['proxy']['no']) || ! GuzzleHttp\Utils::isHostInNoProxy($host, $options['proxy']['no'])) {
                        $uri = new Uri($options['proxy'][$scheme]);
                    }
                }
            } else {
                $uri = new Uri($options['proxy']);
            }

            if ($uri) {
                // choose http proxy or socks5 proxy
                $isSocks5Proxy = $uri->getScheme() === 'socks5h';
                $proxySettingPrefix = $isSocks5Proxy ? 'socks5' : 'http_proxy';

                // cover httpOrSocks5_proxy settings and other necessary args
                $settings[$proxySettingPrefix . '_host'] = $uri->getHost();
                $settings[$proxySettingPrefix . '_port'] = $this->getPort($uri);
                if ($uri->getUserInfo()) {
                    [$user, $password] = explode(':', $uri->getUserInfo());
                    $settings[$proxySettingPrefix . '_' . ($isSocks5Proxy ? 'username' : 'user')] = $user;
                    if (!empty($password)) {
                        $settings[$proxySettingPrefix . '_password'] = $password;
                    }
                }
            }
        }

        // SSL KEY
        isset($options['ssl_key']) && $settings['ssl_key_file'] = $options['ssl_key'];
        isset($options['cert']) && $settings['ssl_cert_file'] = $options['cert'];

        // Swoole Setting
        if (isset($options['swoole']) && is_array($options['swoole'])) {
            $settings = array_replace($settings, $options['swoole']);
        }

        return $settings;
    }

    protected function getResponse(RawResponse $raw, RequestInterface $request, array $options, float $transferTime)
    {
        $body = $raw->body;
        $sink = $options['sink'] ?? null;
        if (isset($sink) && (is_string($sink) || is_resource($sink))) {
            $body = $this->createSink($body, $sink);
        }

        $response = new Psr7\Response(
            $raw->statusCode,
            $raw->headers,
            $body
        );

        if ($callback = $options[RequestOptions::ON_STATS] ?? null) {
            $stats = new TransferStats(
                $request,
                $response,
                $transferTime,
                $raw->statusCode,
                []
            );

            $callback($stats);
        }

        return $response;
    }

    protected function createStream(string $body): StreamInterface
    {
        return Utils::streamFor($body);
    }

    /**
     * @param resource|string $stream
     */
    protected function createSink(string $body, $stream)
    {
        if (is_string($stream)) {
            $stream = fopen($stream, 'w+');
        }
        if ($body !== '') {
            fwrite($stream, $body);
        }

        return $stream;
    }

    /**
     * @throws InvalidArgumentException
     */
    protected function getPort(UriInterface $uri): int
    {
        if ($port = $uri->getPort()) {
            return $port;
        }
        if (isset(self::$defaultPorts[$uri->getScheme()])) {
            return self::$defaultPorts[$uri->getScheme()];
        }
        throw new InvalidArgumentException("Unsupported scheme from the URI {$uri->__toString()}");
    }
}
