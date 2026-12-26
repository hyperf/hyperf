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

namespace Hyperf\Di;

use Hyperf\Engine\Channel;
use Throwable;

/**
 * @internal
 */
class ResolvingEntry
{
    public ?Channel $channel = null;

    public bool $resolved = false;

    public mixed $result = null;

    public ?Throwable $throwable = null;

    public function __construct(public readonly int $cid)
    {
    }
}
