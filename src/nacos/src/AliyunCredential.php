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

namespace Hyperf\Nacos;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Hyperf\Codec\Json;
use Hyperf\Nacos\Exception\RequestException;
use Throwable;

class AliyunCredential
{
    public const METADATA_URL = 'http://100.100.100.200/latest/meta-data/ram/security-credentials/';

    /**
     * Refresh STS credentials this many seconds before expiration.
     */
    protected const REFRESH_AHEAD_SECONDS = 180;

    /**
     * @var null|array{access_key: string, access_secret: string, security_token: string}
     */
    protected ?array $stsCredential = null;

    protected int $expiresAt = 0;

    protected ?ClientInterface $client = null;

    public function __construct(protected Config $config, ?ClientInterface $client = null)
    {
        $this->client = $client;
    }

    /**
     * Resolve Aliyun access credentials for the configured auth mode.
     *
     * @return null|array{access_key: string, access_secret: string, security_token: ?string}
     */
    public function resolve(): ?array
    {
        $ramRoleName = $this->config->getRamRoleName();
        if ($ramRoleName !== null && $ramRoleName !== '') {
            return $this->resolveStsCredential($ramRoleName);
        }

        $accessKey = $this->config->getAccessKey();
        if ($accessKey === null || $accessKey === '') {
            return null;
        }

        $stsToken = $this->config->getStsToken();

        return [
            'access_key' => $accessKey,
            'access_secret' => (string) $this->config->getAccessSecret(),
            'security_token' => $stsToken !== null && $stsToken !== '' ? $stsToken : null,
        ];
    }

    /**
     * @return array{access_key: string, access_secret: string, security_token: string}
     */
    protected function resolveStsCredential(string $ramRoleName): array
    {
        if ($this->stsCredential !== null && $this->expiresAt - time() > static::REFRESH_AHEAD_SECONDS) {
            return $this->stsCredential;
        }

        try {
            $response = $this->client()->request('GET', static::METADATA_URL . $ramRoleName, [
                'timeout' => 1,
                'connect_timeout' => 1,
            ]);
        } catch (GuzzleException $e) {
            throw new RequestException('Failed to fetch STS credential from metadata server: ' . $e->getMessage(), 0, $e);
        }

        $statusCode = $response->getStatusCode();
        $contents = (string) $response->getBody();
        if ($statusCode !== 200) {
            throw new RequestException($contents, $statusCode);
        }

        try {
            $data = Json::decode($contents);
        } catch (Throwable $e) {
            throw new RequestException('Invalid STS credential response from metadata server: ' . $e->getMessage(), $statusCode, $e);
        }

        if (! is_array($data)) {
            throw new RequestException('Invalid STS credential response from metadata server.', $statusCode);
        }

        if (isset($data['Code']) && $data['Code'] !== 'Success') {
            throw new RequestException((string) ($data['Message'] ?? $data['Code']), $statusCode);
        }

        if (empty($data['AccessKeyId']) || empty($data['AccessKeySecret']) || empty($data['SecurityToken'])) {
            throw new RequestException('Invalid STS credential response from metadata server.', $statusCode);
        }

        $this->stsCredential = [
            'access_key' => (string) $data['AccessKeyId'],
            'access_secret' => (string) $data['AccessKeySecret'],
            'security_token' => (string) $data['SecurityToken'],
        ];
        $this->expiresAt = isset($data['Expiration']) ? (int) strtotime((string) $data['Expiration']) : 0;

        return $this->stsCredential;
    }

    protected function client(): ClientInterface
    {
        if ($this->client === null) {
            $config = $this->config->getGuzzleConfig();
            $config['http_errors'] = false;
            $this->client = new Client($config);
        }

        return $this->client;
    }
}
