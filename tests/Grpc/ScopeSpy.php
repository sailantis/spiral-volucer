<?php

declare(strict_types=1);

namespace Sailantis\SpiralVolucer\Tests\Grpc;

use Psr\Container\ContainerInterface;
use Spiral\Core\Container;
use Spiral\Core\Scope;
use Spiral\Core\ScopeInterface;

/**
 * Spiral's own container, plus a record of the scopes it was asked to run.
 *
 * A spy rather than a stand-in: `runScope()` is the primitive the bridge relies on, and what is
 * asserted is which scope was asked for — a detail a fake would have to reimplement to be useful.
 */
final class ScopeSpy implements ScopeInterface, ContainerInterface
{
    /** @var list<string|null> */
    public array $scopes = [];

    public function __construct(private readonly Container $container)
    {
    }

    public function runScope(Scope|array $bindings, callable $scope): mixed
    {
        $this->scopes[] = $bindings instanceof Scope
            ? (is_object($bindings->name) ? (string) $bindings->name->value : $bindings->name)
            : null;

        return $this->container->runScope($bindings, $scope);
    }

    public function get(string $id): mixed
    {
        return $this->container->get($id);
    }

    public function has(string $id): bool
    {
        return $this->container->has($id);
    }
}
