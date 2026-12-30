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

use Hyperf\Context\ApplicationContext;

abstract class AbstractLazyLoadService
{
    public function __construct(protected string $data)
    {
    }

    public function show(): string
    {
        return $this->data;
    }

    public function foo(): string
    {
        return 'parent';
    }

    public function context(ApplicationContext $context): void
    {
    }

    public function merge(self $other): self
    {
        return $other;
    }
}
