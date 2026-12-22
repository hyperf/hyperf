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

namespace Hyperf\Coordinator;

use Hyperf\Engine\Channel;
use RuntimeException;

class Coordinator
{
    private Channel $channel;

    public function __construct()
    {
        $this->channel = new Channel(1);
    }

    /**
     * Yield the current coroutine for a given timeout,
     * unless the coordinator is woke up from outside.
     *
     * @param float|int $timeout
     * @return bool returns true if the coordinator has been woken up
     */
    public function yield($timeout = -1): bool
    {
        $result = $this->channel->pop((float) $timeout);
        if ($result === false) {
            if ($this->channel->isClosing()) {
                return true;
            }

            if ($this->channel->isTimeout()) {
                return false;
            }

            throw new RuntimeException('Yield failed, the coordinator channel was broken.');
        }

        return $this->channel->isClosing();
    }

    public function isClosing(): bool
    {
        return $this->channel->isClosing();
    }

    /**
     * Wakeup all coroutines yielding for this coordinator.
     */
    public function resume(): void
    {
        $this->channel->close();
    }
}
