<?php

declare(strict_types=1);

namespace Sailantis\SpiralVolucer\Grpc;

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Volucer\Grpc\ServiceDispatcher;

/**
 * The SDK's dispatcher, wired to the Spiral container.
 *
 * The dispatcher itself is framework-agnostic: it knows how to strip a gRPC frame and how to turn
 * a thrown exception into a status code, but not how to build a handler or where to report an
 * unexpected failure. This wires those two seams to Spiral — handlers are resolved through the
 * container like any other service, and failures go to the application's logger.
 */
final class GrpcDispatcher
{
    /**
     * Build a dispatcher with the given services registered.
     *
     * The handler is resolved **through the container**, which is Spiral's own rule and its own
     * answer: `has()` reports false for a class nobody registered, while `get()` autowires it from
     * its constructor anyway. So there is no fallback to `new` here — that would bypass the
     * autowiring the container can do, and a handler with dependencies would arrive half-built.
     *
     * Handlers are resolved **once**, at registration, so a handler is an ordinary long-lived
     * service. A dependency it needs per call should be resolved at call time, which is what the
     * scope in {@see GrpcWorker} ends for it.
     *
     * @param array<string, class-string> $services gRPC service name => handler class
     */
    public static function create(ContainerInterface $container, array $services = []): ServiceDispatcher
    {
        $dispatcher = new ServiceDispatcher(
            static function (string $class) use ($container): object {
                $handler = $container->get($class);

                if (!is_object($handler)) {
                    throw new \RuntimeException(sprintf(
                        'the container returned %s for %s; a gRPC handler must be an object',
                        get_debug_type($handler),
                        $class,
                    ));
                }

                return $handler;
            },
            self::reporter($container),
        );

        foreach ($services as $name => $handler) {
            $dispatcher->service($name, $handler);
        }

        return $dispatcher;
    }

    /**
     * A logger seam, or null to fall back to the SDK's `error_log()`.
     *
     * A gRPC client reads only a status code, so an unexpected failure needs a second channel to
     * be diagnosable at all. Spiral binds `Psr\Log\LoggerInterface` in a booted application; a bare
     * container has none, and a missing logger must not be fatal on the path that *reports* an
     * error.
     */
    private static function reporter(ContainerInterface $container): ?\Closure
    {
        if (!$container->has(LoggerInterface::class)) {
            return null;
        }

        $logger = $container->get(LoggerInterface::class);

        if (!$logger instanceof LoggerInterface) {
            return null;
        }

        return static function (string $message, \Throwable $error) use ($logger): void {
            $logger->error($message, ['exception' => $error]);
        };
    }
}
