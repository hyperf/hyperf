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

namespace Hyperf\Retry\Annotation;

use Attribute;
use Hyperf\Retry\BackoffStrategy;

#[Attribute(Attribute::TARGET_METHOD)]
class BackoffRetryThrowable extends RetryThrowable
{
    public function __construct(int $base = 100, string $sleepStrategyClass = BackoffStrategy::class)
    {
        parent::__construct();

        $this->base = $base;
        $this->sleepStrategyClass = $sleepStrategyClass;
    }
}
