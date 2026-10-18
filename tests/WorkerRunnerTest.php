<?php

declare(strict_types=1);

namespace Sailantis\SpiralVolucer\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sailantis\SpiralVolucer\WorkerRunner;
use Spiral\Core\Container;
use Spiral\Core\ScopeInterface;
use Volucer\Frame;
use Volucer\Header;
use Volucer\MessageType;
use Volucer\Request as VolucerRequest;
use Volucer\Worker;

/**
 * The isolation, which is the acceptance criterion rather than "it serves a request".
 *
 * Spiral is where that is most nearly free, because `runScope()` is the primitive it was built
 * with. What these tests prove is that the bridge actually uses it: a binding registered inside
 * one request must not be visible in the next, and the outer container must survive.
 */
final class WorkerRunnerTest extends TestCase
{
    private static function request(array $overrides = []): VolucerRequest
    {
        return new VolucerRequest(
            method: $overrides['method'] ?? 'GET',
            uri: $overrides['uri'] ?? '/',
            protocol: $overrides['protocol'] ?? 'HTTP/1.1',
            headers: $overrides['headers'] ?? ['Host' => 'example.test'],
            remoteAddr: $overrides['remoteAddr'] ?? '127.0.0.1',
            scriptFilename: $overrides['scriptFilename'] ?? '/srv/app/public/index.php',
            https: $overrides['https'] ?? false,
            body: $overrides['body'] ?? '',
        );
    }

    /**
     * @param callable(ServerRequestInterface, Container): ResponseInterface $handler
     * @return array{0: WorkerRunner, 1: Container}
     */
    private function runner(callable $handler): array
    {
        [$http, $container] = TestHttp::build($handler);

        return [new WorkerRunner($http, $container), $container];
    }

    public function test_one_request_reaches_the_dispatcher_and_comes_back(): void
    {
        [$runner] = $this->runner(static function (ServerRequestInterface $request): ResponseInterface {
            $psr17 = new \Nyholm\Psr7\Factory\Psr17Factory();
            $body = $psr17->createStream(json_encode([
                'method' => $request->getMethod(),
                'path' => $request->getUri()->getPath(),
                'query' => $request->getQueryParams(),
                'post' => $request->getParsedBody(),
                'header' => $request->getHeaderLine('Accept'),
            ], JSON_THROW_ON_ERROR));

            return $psr17->createResponse(200)
                ->withHeader('Content-Type', 'application/json')
                ->withBody($body);
        });

        $response = $runner->dispatch(self::request([
            'method' => 'POST',
            'uri' => '/items?id=7',
            'headers' => [
                'Host' => 'example.test',
                'Accept' => 'application/json',
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
            'body' => 'name=widget',
        ]));

        self::assertSame(200, $response->status);
        $payload = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('POST', $payload['method']);
        self::assertSame('/items', $payload['path']);
        self::assertSame(['id' => '7'], $payload['query']);
        self::assertSame(['name' => 'widget'], $payload['post']);
        self::assertSame('application/json', $payload['header']);
    }

    public function test_each_request_runs_in_its_own_scope(): void
    {
        // The probe is `CurrentRequest`, which Spiral declares `#[Scope('http')]`: inside a scope
        // it is a fresh instance holding the request just handed to `handle()`. Two things follow,
        // and both are asserted ? each request saw *its own* request object, and nothing leaked
        // into the outer container afterwards.
        $seen = [];
        [$runner, $container] = $this->runner(
            static function (ServerRequestInterface $request) use (&$seen): ResponseInterface {
                $psr17 = new \Nyholm\Psr7\Factory\Psr17Factory();
                $seen[] = spl_object_id($request);

                return $psr17->createResponse(200)
                    ->withBody($psr17->createStream($request->getUri()->getPath()));
            },
        );

        $runner->dispatch(self::request(['uri' => '/first']));
        $runner->dispatch(self::request(['uri' => '/second']));

        self::assertCount(2, $seen);
        self::assertNotSame($seen[0], $seen[1], 'each request was a distinct object');

        // And the scoped instance did not survive: the root container's `CurrentRequest` is a
        // different object with no request in it, which is what "the scope ended" means.
        self::assertNull(
            $container->get(\Spiral\Http\CurrentRequest::class)->get(),
            'a request-scoped service must not hold the last request after the scope ended',
        );
    }

    public function test_two_requests_do_not_see_each_others_state(): void
    {
        // What the bridge guarantees is the *PSR-7* view, because that is what Spiral's pipeline
        // hands the handler: query, body and cookies all arrive per request. The superglobals are
        // populated for the middleware that reads them, and Spiral's own pipeline clears them ?
        // so asserting them here would be asserting the framework rather than the bridge. The
        // `finally` in `run()` clears them too, which is what `test_a_request_ends_with_clean_
        // superglobals` covers.
        $seen = [];
        [$runner] = $this->runner(
            static function (ServerRequestInterface $request) use (&$seen): ResponseInterface {
                $seen[] = [
                    $request->getUri()->getPath(),
                    $request->getQueryParams(),
                    $request->getParsedBody(),
                    $request->getCookieParams(),
                    $request->getAttribute('server_params')['REMOTE_ADDR'] ?? null,
                ];
                $psr17 = new \Nyholm\Psr7\Factory\Psr17Factory();

                return $psr17->createResponse(200)->withBody($psr17->createStream('ok'));
            },
        );

        $runner->dispatch(self::request([
            'uri' => '/first?x=1',
            'method' => 'POST',
            'headers' => [
                'Host' => 'example.test',
                'Cookie' => 'a=1',
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
            'body' => 'posted=1',
            'remoteAddr' => '10.0.0.1',
        ]));

        $runner->dispatch(self::request(['uri' => '/second', 'remoteAddr' => '10.0.0.2']));

        self::assertSame(
            ['/first', ['x' => '1'], ['posted' => '1'], ['a' => '1'], '10.0.0.1'],
            $seen[0],
        );
        self::assertSame(
            ['/second', [], null, [], '10.0.0.2'],
            $seen[1],
            'the second request must not inherit the first one\'s query, body, cookies or address',
        );
    }

    public function test_a_request_ends_with_clean_superglobals(): void
    {
        // The `finally` in `run()` is the bridge's own reset, and it is what an operator relies
        // on after a request that threw: whatever the framework left behind is gone.
        $seen = [];
        [$runner] = $this->runner(
            static function (ServerRequestInterface $request) use (&$seen): ResponseInterface {
                $seen[] = [$_GET, $_POST, $_COOKIE];
                $psr17 = new \Nyholm\Psr7\Factory\Psr17Factory();

                return $psr17->createResponse(200)->withBody($psr17->createStream('ok'));
            },
        );

        $this->drive($runner, [self::request(['uri' => '/only?x=1'])]);

        self::assertStringContainsString('x', json_encode($seen[0]) ?: '');
        self::assertSame([], $_GET, 'no query survived the request');
        self::assertSame([], $_POST);
        self::assertSame([], $_COOKIE);
        self::assertSame([], $_SERVER);
    }

    public function test_a_throwing_handler_keeps_the_worker_serving(): void
    {
        $calls = 0;
        [$runner] = $this->runner(static function (ServerRequestInterface $request) use (&$calls): ResponseInterface {
            $calls++;
            $psr17 = new \Nyholm\Psr7\Factory\Psr17Factory();

            if ($request->getUri()->getPath() === '/boom') {
                throw new \RuntimeException('boom');
            }

            return $psr17->createResponse(200)->withBody($psr17->createStream($request->getUri()->getPath()));
        });

        $answers = $this->drive($runner, [
            self::request(['uri' => '/boom']),
            self::request(['uri' => '/after']),
        ]);

        self::assertSame(2, $calls);
        self::assertSame(500, $answers[0]['status'], 'a throwing handler is a 500, not a dead worker');
        self::assertSame(200, $answers[1]['status']);
        self::assertSame('/after', $answers[1]['body']);
    }

    /**
     * Drive a runner over an in-memory channel.
     *
     * The real loop is used rather than calling `dispatch()` twice, because the `finally` that
     * resets the superglobals is inside `run()`; a test that skipped it would assert the wrong
     * function.
     *
     * @param list<VolucerRequest> $requests
     * @return list<array{status: int, body: string}>
     */
    private function drive(WorkerRunner $runner, array $requests): array
    {
        $server = fopen('php://memory', 'r+');
        $client = fopen('php://memory', 'r+');

        fwrite($client, (new Frame(MessageType::HELLO, 0))->encode());

        foreach ($requests as $index => $request) {
            $payload = json_encode([
                'method' => $request->method,
                'uri' => $request->uri,
                'protocol' => $request->protocol,
                'headers' => $request->headers,
                'remote_addr' => $request->remoteAddr,
                'body_len' => strlen($request->body),
                'script_filename' => $request->scriptFilename,
                'https' => $request->https,
            ], JSON_THROW_ON_ERROR);

            fwrite($client, (new Frame(MessageType::REQUEST, $index + 1, $payload))->encode());
            if ($request->body !== '') {
                fwrite($client, (new Frame(
                    MessageType::BODY,
                    $index + 1,
                    $request->body,
                    Header::FLAG_LAST,
                ))->encode());
            }
        }

        rewind($client);
        $runner->run(new Worker($client, $server, fopen('php://memory', 'w+')));

        rewind($server);
        $raw = (string) stream_get_contents($server);

        $answers = [];
        $offset = 0;
        while ($offset < strlen($raw)) {
            $header = Header::decode(substr($raw, $offset, Header::HEADER_LEN));
            $payload = substr($raw, $offset + Header::HEADER_LEN, $header->payloadLen);
            $offset += Header::HEADER_LEN + $header->payloadLen;

            if ($header->messageType === MessageType::RESPONSE) {
                $head = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
                $answers[] = ['status' => $head['status'], 'body' => ''];
            } elseif ($header->messageType === MessageType::BODY) {
                $answers[count($answers) - 1]['body'] .= $payload;
            }
        }

        return $answers;
    }
}
