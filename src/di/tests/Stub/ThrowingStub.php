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

namespace HyperfTest\Di\Stub;

use RuntimeException;

class ThrowingStub
{
    public function fail(int $code = 0): void
    {
        throw new RuntimeException('line map', $code);
    }

    public function failInsideClosure(): void
    {
        $runner = static function (): void {
            throw new RuntimeException('closure line map');
        };
        $runner();
    }

    public function failAfterMagicConst(): string
    {
        $file = __FILE__;
        if ($file === '') {
            return __DIR__;
        }
        $method = __METHOD__;
        throw new RuntimeException($method);
    }

    public function dynamicStaticCall(string $method): mixed
    {
        return self::$method();
    }

    public function failInMatch(int $value): string
    {
        return match ($value) {
            1 => 'ok',
            default => throw new RuntimeException('match line map'),
        };
    }

    public static function ping(): string
    {
        return 'pong';
    }
}
