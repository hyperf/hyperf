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

namespace Hyperf\Coroutine;

use Closure;
use Hyperf\Coroutine\Exception\ChannelClosedException;
use Hyperf\Coroutine\Exception\ExceptionThrower;
use Hyperf\Coroutine\Exception\WaitTimeoutException;
use Hyperf\Engine\Channel;
use Throwable;

class Waiter
{
    protected float $pushTimeout = 10.0;

    protected float $popTimeout = 10.0;

    public function __construct(float $timeout = 10.0)
    {
        $this->popTimeout = $timeout;
    }

    /**
     * @template TReturn
     *
     * @param Closure():TReturn $closure
     * @param null|float $timeout seconds
     * @return TReturn
     */
    public function wait(Closure $closure, ?float $timeout = null)
    {
        if ($timeout === null) {
            $timeout = $this->popTimeout;
        }

        $channel = new Channel(1);
        Coroutine::create(function () use ($channel, $closure) {
            try {
                $result = $closure();
            } catch (Throwable $exception) {
                $result = new ExceptionThrower($exception);
            } finally {
                $channel->push($result ?? null, $this->pushTimeout);
            }
        });

        $result = $channel->pop($timeout);
        if ($result === false) {
            if ($channel->isClosing()) {
                throw new ChannelClosedException('Channel wait failed, reason: The channel was closed.');
            }

            if ($channel->isTimeout()) {
                throw new WaitTimeoutException(sprintf('Channel wait failed, reason: Timed out for %s s', $timeout));
            }

            // The channel is created for every wait and never reused, so a false result which is
            // neither closed nor timed out can only be the value returned by the closure. It is a
            // valid result and is therefore not treated as a channel error.
        }
        if ($result instanceof ExceptionThrower) {
            throw $result->getThrowable();
        }

        return $result;
    }
}
