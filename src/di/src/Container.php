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

use Hyperf\Contract\ContainerInterface as HyperfContainerInterface;
use Hyperf\Coroutine\Coroutine;
use Hyperf\Di\Definition\DefinitionInterface;
use Hyperf\Di\Definition\ObjectDefinition;
use Hyperf\Di\Exception\DependencyException;
use Hyperf\Di\Exception\InvalidArgumentException;
use Hyperf\Di\Exception\NotFoundException;
use Hyperf\Di\Resolver\ResolverDispatcher;
use Hyperf\Engine\Channel;
use Psr\Container\ContainerInterface as PsrContainerInterface;
use Throwable;

class Container implements HyperfContainerInterface
{
    /**
     * Map of entries that are already resolved.
     */
    protected array $resolvedEntries;

    /**
     * Map of in-flight coroutine resolutions keyed by entry ID.
     *
     * @var array<int|string, ResolvingEntry>
     */
    protected array $loading = [];

    /**
     * Wait-for graph mapping waiting coroutine ID to owner coroutine ID.
     *
     * @var array<int, int>
     */
    protected array $waiting = [];

    /**
     * Timeout in seconds when waiting for another coroutine to resolve the same entry.
     * Acts as a safeguard against external hidden deadlocks (e.g. parent-child coroutine waits).
     * Set to a negative value in a subclass to wait indefinitely.
     */
    protected float $waitTimeout = 10.0;

    /**
     * Map of definitions that are already fetched (local cache).
     */
    protected array $fetchedDefinitions = [];

    protected Resolver\ResolverInterface $definitionResolver;

    /**
     * Container constructor.
     */
    public function __construct(protected Definition\DefinitionSourceInterface $definitionSource)
    {
        $this->definitionResolver = new ResolverDispatcher($this);
        // Auto-register the container.
        $this->resolvedEntries = [
            self::class => $this,
            PsrContainerInterface::class => $this,
            HyperfContainerInterface::class => $this,
        ];
    }

    /**
     * @internal
     */
    public function make(string $name, array $parameters = [])
    {
        $definition = $this->getDefinition($name);

        if (! $definition) {
            throw new NotFoundException("No entry or class found for '{$name}'");
        }

        return $this->resolveDefinition($definition, $parameters);
    }

    /**
     * @internal
     * @param mixed $entry
     */
    public function set(string $name, $entry): void
    {
        $this->resolvedEntries[$name] = $entry;
    }

    /**
     * @internal
     */
    public function unbind(string $name): void
    {
        if ($this->has($name)) {
            unset($this->resolvedEntries[$name]);
        }
    }

    /**
     * @internal
     * @param mixed $definition
     */
    public function define(string $name, $definition): void
    {
        $this->setDefinition($name, $definition);
    }

    /**
     * @param mixed $id
     */
    public function get($id)
    {
        // If the entry is already resolved we return it
        if (isset($this->resolvedEntries[$id]) || array_key_exists($id, $this->resolvedEntries)) {
            return $this->resolvedEntries[$id];
        }

        $cid = Coroutine::id();
        if ($cid <= 0) {
            return $this->resolvedEntries[$id] = $this->make($id);
        }

        if (isset($this->loading[$id])) {
            $entry = $this->loading[$id];
            if ($this->hasWaitingCycle($cid, $entry->cid)) {
                // Intentionally bypass waiting and avoid writing to $resolvedEntries here:
                // true circular dependencies will be caught by DepthGuard, while conditional
                // non-infinite recursion falls back to a non-singleton instance without
                // overwriting the leader coroutine's eventual singleton entry.
                return $this->make($id);
            }

            return $this->waitResolving($id, $cid, $entry);
        }

        $entry = new ResolvingEntry($cid);
        $this->loading[$id] = $entry;
        try {
            $result = $this->make($id);
            $entry->result = $this->resolvedEntries[$id] = $result;
            $entry->resolved = true;
            return $result;
        } catch (Throwable $throwable) {
            $entry->throwable = $throwable;
            throw $throwable;
        } finally {
            unset($this->loading[$id]);
            $entry->channel?->close();
        }
    }

    /**
     * @param mixed $id
     */
    public function has($id): bool
    {
        if (! is_string($id)) {
            throw new InvalidArgumentException(sprintf('The name parameter must be of type string, %s given', is_object($id) ? get_class($id) : gettype($id)));
        }

        if (array_key_exists($id, $this->resolvedEntries)) {
            return true;
        }

        $definition = $this->getDefinition($id);
        if ($definition === null) {
            return false;
        }

        if ($definition instanceof ObjectDefinition) {
            return $definition->isInstantiable();
        }

        return true;
    }

    protected function waitResolving(mixed $id, int $cid, ResolvingEntry $entry): mixed
    {
        $channel = $entry->channel ??= new Channel(1);
        $this->waiting[$cid] = $entry->cid;
        try {
            $channel->pop($this->waitTimeout);
        } finally {
            unset($this->waiting[$cid]);
        }

        if ($entry->throwable !== null) {
            throw $entry->throwable;
        }
        if ($entry->resolved) {
            return $entry->result;
        }

        throw new DependencyException(sprintf(
            'Failed to wait for entry "%s" to be resolved%s.',
            is_scalar($id) ? (string) $id : get_debug_type($id),
            $channel->isTimeout() ? ' (timed out)' : ''
        ));
    }

    protected function hasWaitingCycle(int $waiterCid, int $ownerCid): bool
    {
        $cursor = $ownerCid;
        $visited = [];
        while ($cursor !== null) {
            if ($cursor === $waiterCid || isset($visited[$cursor])) {
                return true;
            }
            $visited[$cursor] = true;
            $cursor = $this->waiting[$cursor] ?? null;
        }

        return false;
    }

    /**
     * @param array|callable|string $definition
     */
    protected function setDefinition(string $name, $definition): void
    {
        // Clear existing entry if it exists
        if (array_key_exists($name, $this->resolvedEntries)) {
            unset($this->resolvedEntries[$name]);
        }
        $this->fetchedDefinitions = []; // Completely clear this local cache

        $this->definitionSource->addDefinition($name, $definition);
    }

    protected function getDefinition(string $name): ?DefinitionInterface
    {
        // Local cache that avoids fetching the same definition twice
        if (! array_key_exists($name, $this->fetchedDefinitions)) {
            $this->fetchedDefinitions[$name] = $this->definitionSource->getDefinition($name);
        }

        return $this->fetchedDefinitions[$name];
    }

    /**
     * Resolves a definition.
     */
    protected function resolveDefinition(DefinitionInterface $definition, array $parameters = [])
    {
        return $this->definitionResolver->resolve($definition, $parameters);
    }
}
