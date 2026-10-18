<?php

declare(strict_types=1);

namespace Sailantis\SpiralVolucer\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Spiral\Core\Container;
use Spiral\Http\Config\HttpConfig;
use Spiral\Http\Http;
use Spiral\Http\Pipeline;

/**
 * A Spiral HTTP dispatcher backed by a closure, for testing the bridge without an application.
 *
 * The container and pipeline are Spiral's own rather than a stand-in, because the thing under
 * test is the scope: a fake container would have no scope to run in and the isolation assertion
 * would prove nothing.
 */
final class TestHttp
{
    /**
     * Build a dispatcher whose handler is `$handler`.
     *
     * @param callable(ServerRequestInterface): ResponseInterface $handler
     * @return array{0: Http, 1: Container}
     */
    public static function build(callable $handler, array $middleware = []): array
    {
        $container = new Container();
        $psr17 = new Psr17Factory();

        $config = new HttpConfig([
            'basePath' => '/',
            'headers' => ['Content-Type' => 'text/html; charset=UTF-8'],
            'middleware' => [],
            'chunkSize' => null,
            'inputBags' => [],
        ]);

        $pipeline = new Pipeline($container);
        $http = new Http($config, $pipeline, $psr17, $container);
        $http->setHandler($handler);

        return [$http, $container];
    }
}
