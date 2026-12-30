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

namespace Hyperf\Cache\Driver;

use Hyperf\Cache\Exception\InvalidArgumentException;
use Hyperf\Redis\Redis;
use Hyperf\Redis\RedisFactory;
use Psr\Container\ContainerInterface;

class RedisDriver extends Driver implements KeyCollectorInterface
{
    protected Redis $redis;

    public function __construct(ContainerInterface $container, array $config)
    {
        parent::__construct($container, $config);

        $this->redis = $container->get(RedisFactory::class)->get($config['options']['pool'] ?? 'default');
    }

    public function get($key, $default = null): mixed
    {
        $res = $this->redis->get($this->getCacheKey($key));
        if ($res === false) {
            return $default;
        }

        return $this->packer->unpack($res);
    }

    public function fetch(string $key, $default = null): array
    {
        $res = $this->redis->get($this->getCacheKey($key));
        if ($res === false) {
            return [false, $default];
        }

        return [true, $this->packer->unpack($res)];
    }

    public function set($key, $value, $ttl = null): bool
    {
        $seconds = $this->secondsUntil($ttl);
        $res = $this->packer->pack($value);
        if ($seconds > 0) {
            return $this->redis->set($this->getCacheKey($key), $res, ['EX' => $seconds]);
        }

        return $this->redis->set($this->getCacheKey($key), $res);
    }

    public function delete($key): bool
    {
        return (bool) $this->redis->del($this->getCacheKey($key));
    }

    public function clear(): bool
    {
        return $this->clearPrefix('');
    }

    public function getMultiple($keys, $default = null): iterable
    {
        $cacheKeys = array_map(function ($key) {
            return $this->getCacheKey($key);
        }, $keys);

        $values = $this->redis->mget($cacheKeys);
        $result = [];
        foreach ($keys as $i => $key) {
            $result[$key] = $values[$i] === false ? $default : $this->packer->unpack($values[$i]);
        }

        return $result;
    }

    public function setMultiple($values, $ttl = null): bool
    {
        if (! is_array($values)) {
            throw new InvalidArgumentException('The values is invalid!');
        }

        $cacheKeys = [];
        foreach ($values as $key => $value) {
            $cacheKeys[$this->getCacheKey($key)] = $this->packer->pack($value);
        }

        $seconds = $this->secondsUntil($ttl);
        if ($seconds > 0) {
            foreach ($cacheKeys as $key => $value) {
                $this->redis->set($key, $value, ['EX' => $seconds]);
            }

            return true;
        }

        return $this->redis->mset($cacheKeys);
    }

    public function deleteMultiple($keys): bool
    {
        $cacheKeys = array_map(function ($key) {
            return $this->getCacheKey($key);
        }, $keys);

        return (bool) $this->redis->del(...$cacheKeys);
    }

    public function has($key): bool
    {
        return (bool) $this->redis->exists($this->getCacheKey($key));
    }

    public function clearPrefix(string $prefix): bool
    {
        $targetPrefix = $this->getCacheKey($prefix);
        $redisPrefix = $this->redis->getOption(\Redis::OPT_PREFIX);
        $hasRedisPrefix = is_string($redisPrefix) && $redisPrefix !== '';
        $prefixLength = $hasRedisPrefix ? strlen($redisPrefix) : 0;
        $expectedPrefix = $hasRedisPrefix ? $redisPrefix . $targetPrefix : $targetPrefix;

        $scanPrefixed = false;
        if ($hasRedisPrefix && defined(\Redis::class . '::SCAN_PREFIX')) {
            $scanOption = $this->redis->getOption(\Redis::OPT_SCAN);
            $scanPrefixed = is_int($scanOption) && ($scanOption & \Redis::SCAN_PREFIX) === \Redis::SCAN_PREFIX;
        }

        if ($hasRedisPrefix && $scanPrefixed && strpbrk($redisPrefix, '*?[]\\') !== false) {
            $cursor = '0';
            $pattern = $this->escapeScanPattern($expectedPrefix) . '*';
            while (true) {
                $result = $this->redis->rawCommand('SCAN', $cursor, 'MATCH', $pattern, 'COUNT', 10000);
                if (! is_array($result) || ! isset($result[0], $result[1]) || ! is_array($result[1])) {
                    break;
                }

                $cursor = (string) $result[0];
                if ($result[1] !== []) {
                    $this->deleteMatchedKeys($result[1], $expectedPrefix, $hasRedisPrefix, $prefixLength);
                }

                if ($cursor === '' || $cursor === '0') {
                    break;
                }
            }

            return true;
        }

        $iterator = null;
        $pattern = $this->escapeScanPattern($hasRedisPrefix && $scanPrefixed ? $targetPrefix : $expectedPrefix) . '*';
        while (true) {
            $keys = $this->redis->scan($iterator, $pattern, 10000);
            if (is_array($keys) && ! empty($keys)) {
                $this->deleteMatchedKeys($keys, $expectedPrefix, $hasRedisPrefix, $prefixLength);
            }

            if (empty($iterator)) {
                break;
            }
        }

        return true;
    }

    public function addKey(string $collector, string $key): bool
    {
        return (bool) $this->redis->sAdd($this->getCacheKey($collector), $key);
    }

    public function keys(string $collector): array
    {
        $keys = $this->redis->sMembers($this->getCacheKey($collector));
        return is_array($keys) === false ? [] : $keys;
    }

    public function delKey(string $collector, string ...$key): bool
    {
        return (bool) $this->redis->sRem($this->getCacheKey($collector), ...$key);
    }

    public function getConnection(): mixed
    {
        return $this->redis;
    }

    private function escapeScanPattern(string $value): string
    {
        return strtr($value, [
            '\\' => '\\\\',
            '*' => '\*',
            '?' => '\?',
            '[' => '\[',
            ']' => '\]',
        ]);
    }

    private function deleteMatchedKeys(array $keys, string $expectedPrefix, bool $hasRedisPrefix, int $prefixLength): void
    {
        $matchedKeys = [];
        foreach ($keys as $key) {
            if (! is_string($key) || ! str_starts_with($key, $expectedPrefix)) {
                continue;
            }

            $matchedKeys[] = $hasRedisPrefix ? substr($key, $prefixLength) : $key;
        }

        if ($matchedKeys !== []) {
            $this->redis->del(...$matchedKeys);
        }
    }
}
