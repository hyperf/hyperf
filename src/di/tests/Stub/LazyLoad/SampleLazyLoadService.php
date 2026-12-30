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

namespace HyperfTest\Di\Stub\LazyLoad;

class SampleLazyLoadService extends AbstractLazyLoadService
{
    public function foo(): string
    {
        return 'child';
    }
}
