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

namespace HyperfTest\Coroutine;

use Hyperf\Coroutine\Mutex;
use Hyperf\Coroutine\WaitGroup;
use Hyperf\Engine\Channel;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

use function Hyperf\Coroutine\go;

/**
 * @internal
 * @coversNothing
 */
#[CoversNothing]
class MutexTest extends TestCase
{
    protected function tearDown(): void
    {
        Mutex::clear('residual');
    }

    public function testMutexLock()
    {
        $chan = new Channel(5);
        $func = function (string $value) use ($chan) {
            if (Mutex::lock('test')) {
                try {
                    usleep(1000);
                    $chan->push($value);
                } finally {
                    Mutex::unlock('test');
                }
            }
        };

        $wg = new WaitGroup(5);
        foreach (['h', 'e', 'l', 'l', 'o'] as $value) {
            go(function () use ($func, $value, $wg) {
                $func($value);
                $wg->done();
            });
        }

        $res = '';
        $wg->wait(1);
        for ($i = 0; $i < 5; ++$i) {
            $res .= $chan->pop(1);
        }

        $this->assertSame('hello', $res);
    }

    public function testMutexLockWithResidualErrorCode()
    {
        $channel = $this->setChannelWithResidualErrorCode('residual');

        $this->assertTrue(Mutex::lock('residual'));
        $this->assertSame(1, $channel->getLength());
    }

    public function testMutexUnlockWithResidualErrorCode()
    {
        $channel = $this->setChannelWithResidualErrorCode('residual');
        $this->assertTrue($channel->push(1));
        $channel->errCode = SWOOLE_CHANNEL_TIMEOUT;

        $this->assertTrue(Mutex::unlock('residual'));
        $this->assertSame(0, $channel->getLength());
    }

    public function testMutexUnlockWithUnknownChannelError()
    {
        $channel = new class(1) extends Channel {
            public function pop(float $timeout = -1): mixed
            {
                return false;
            }

            public function isClosing(): bool
            {
                return false;
            }

            public function isTimeout(): bool
            {
                return false;
            }
        };

        $property = new ReflectionProperty(Mutex::class, 'channels');
        $channels = $property->getValue();
        $channels['residual'] = $channel;
        $property->setValue(null, $channels);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unlock failed, the channel was broken.');
        Mutex::unlock('residual');
    }

    private function setChannelWithResidualErrorCode(string $key): Channel
    {
        $channel = new Channel(1);
        $channel->errCode = SWOOLE_CHANNEL_TIMEOUT;

        $property = new ReflectionProperty(Mutex::class, 'channels');
        $channels = $property->getValue();
        $channels[$key] = $channel;
        $property->setValue(null, $channels);

        return $channel;
    }
}
