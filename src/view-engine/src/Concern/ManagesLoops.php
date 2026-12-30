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

namespace Hyperf\ViewEngine\Concern;

use ArrayObject;
use Countable;
use Hyperf\Collection\Arr;
use Hyperf\Context\Context;
use stdClass;
use WeakMap;

trait ManagesLoops
{
    /**
     * The stack of in-progress loops.
     */
    protected array $loopsStack = [];

    /**
     * Add new loop to the stack.
     *
     * @param null|array|Countable $data
     */
    public function addLoop($data)
    {
        $length = is_countable($data) ? count($data) : null;

        $stack = &$this->currentLoopStack();
        $parent = Arr::last($stack);

        $stack[] = [
            'iteration' => 0,
            'index' => 0,
            'remaining' => $length ?? null,
            'count' => $length,
            'first' => true,
            'last' => isset($length) ? $length == 1 : null,
            'odd' => false,
            'even' => true,
            'depth' => count($stack) + 1,
            'parent' => $parent ? (object) $parent : null,
        ];
    }

    /**
     * Increment the top loop's indices.
     */
    public function incrementLoopIndices()
    {
        $stack = &$this->currentLoopStack();
        $loop = $stack[$index = count($stack) - 1];

        $stack[$index] = array_merge($loop, [
            'iteration' => $loop['iteration'] + 1,
            'index' => $loop['iteration'],
            'first' => $loop['iteration'] == 0,
            'odd' => ! $loop['odd'],
            'even' => ! $loop['even'],
            'remaining' => isset($loop['count']) ? $loop['remaining'] - 1 : null,
            'last' => isset($loop['count']) ? $loop['iteration'] == $loop['count'] - 1 : null,
        ]);
    }

    /**
     * Pop a loop from the top of the loop stack.
     */
    public function popLoop()
    {
        array_pop($this->currentLoopStack());
    }

    /**
     * Get an instance of the last loop in the stack.
     *
     * @return null|stdClass|void
     */
    public function getLastLoop()
    {
        if ($last = Arr::last($this->currentLoopStack())) {
            return (object) $last;
        }
    }

    /**
     * Get the entire loop stack.
     *
     * @return array
     */
    public function getLoopStack()
    {
        return $this->currentLoopStack();
    }

    private function &currentLoopStack(): array
    {
        $context = Context::getContainer();
        if (! $context instanceof ArrayObject) {
            return $this->loopsStack;
        }

        // Context::copy() copies entries, so key by the context object itself.
        static $stacks;
        $stacks ??= new WeakMap();
        $stacks[$context] ??= new WeakMap();
        $stacks[$context][$this] ??= [];
        return $stacks[$context][$this];
    }
}
