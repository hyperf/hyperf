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

namespace Hyperf\ExceptionHandler\Whoops;

use Whoops\Exception\Frame;
use Whoops\Exception\Inspector;

class LineMapInspector extends Inspector
{
    private bool $mapped = false;

    public function __construct($exception)
    {
        // Let parent Inspector use the default factory for previous exceptions
        // so error-handler frame stripping and topDiff() compare raw frames
        // before we resolve proxy locations once on the final collection.
        parent::__construct($exception);
    }

    public function getFrames(array $frameFilters = [])
    {
        $frames = parent::getFrames($frameFilters);
        if (! $this->mapped) {
            $this->mapped = true;
            $frames->map(fn (Frame $frame): Frame => $this->resolveFrame($frame));
        }

        return $frames;
    }

    private function resolveFrame(Frame $frame): Frame
    {
        $raw = $frame->getRawFrame();
        if (! isset($raw['file'], $raw['line'])) {
            return $frame;
        }

        $lineMapFixer = 'Hyperf\Di\Aop\LineMapFixer';
        if (! class_exists($lineMapFixer)) {
            return $frame;
        }

        $location = $lineMapFixer::resolveLocation($raw['file'], $raw['line']);
        if ($location['file'] === $raw['file'] && $location['line'] === $raw['line']) {
            return $frame;
        }

        $raw['file'] = $location['file'];
        $raw['line'] = $location['line'];
        $mapped = new Frame($raw);
        foreach ($frame->getComments() as $comment) {
            $mapped->addComment($comment['comment'], $comment['context']);
        }
        $mapped->setApplication($frame->isApplication());
        return $mapped;
    }
}
