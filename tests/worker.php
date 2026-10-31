<?php

declare(strict_types=1);

/**
 * The worker entry point the end-to-end test runs.
 *
 * It is what a real Spiral front controller would be: build the container, take the HTTP
 * dispatcher out of it, hand both to the worker. The only difference is the handler, which is a
 * closure — so this proves the *bridge* rather than an application.
 */

require __DIR__ . '/../vendor/autoload.php';

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sailantis\SpiralVolucer\Tests\TestHttp;
use Sailantis\SpiralVolucer\WorkerRunner;

[$http, $container] = TestHttp::build(
    static function (ServerRequestInterface $request): ResponseInterface {
        $psr17 = new Psr17Factory();

        // The uploaded files, described rather than dumped: a `UploadedFile` is not serialisable,
        // and what matters is the name, the size and that the bytes are the client's.
        $files = [];
        foreach ($request->getUploadedFiles() as $field => $file) {
            $stream = $file->getStream();
            $stream->rewind();
            $files[$field] = [
                'name' => $file->getClientFilename(),
                'type' => $file->getClientMediaType(),
                'size' => $file->getSize(),
                'contents' => $stream->getContents(),
                'error' => $file->getError(),
            ];
        }

        $body = $psr17->createStream(json_encode([
            'method' => $request->getMethod(),
            'path' => $request->getUri()->getPath(),
            'query' => $request->getQueryParams(),
            'post' => $request->getParsedBody(),
            'files' => $files,
            'cookies' => $request->getCookieParams(),
            'remote_addr' => $request->getAttribute('server_params')['REMOTE_ADDR'] ?? null,
        ], JSON_THROW_ON_ERROR));

        return $psr17->createResponse(200)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($body);
    },
);

(new WorkerRunner($http, $container))->run();
