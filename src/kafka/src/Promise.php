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

namespace Hyperf\Kafka;

use Hyperf\Engine\Channel;
use Hyperf\Kafka\Exception\KafkaException;
use Hyperf\Kafka\Exception\TimeoutException;
use Throwable;

/**
 * @mixin Channel
 */
class Promise
{
    private Channel $chan;

    public function __construct(private int $timeout = 10)
    {
        $this->chan = new Channel(1);
    }

    public function __destruct()
    {
        try {
            $this->chan->close();
        } catch (Throwable) {
        }
    }

    public function __call(string $name, array $arguments): mixed
    {
        return $this->chan->{$name}(...$arguments);
    }

    /**
     * @throws Throwable
     * @throws TimeoutException
     */
    public function wait(): void
    {
        $e = $this->chan->pop($this->timeout);
        if ($e === false) {
            if ($this->chan->isClosing()) {
                // The promise was resolved successfully.
                return;
            }

            if ($this->chan->isTimeout()) {
                throw new TimeoutException('Kafka send timeout.');
            }

            throw new KafkaException('Kafka send failed, unknown channel error.');
        }

        if ($e) {
            throw $e;
        }
    }
}
