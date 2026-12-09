<?php

declare(strict_types=1);

namespace Sailantis\SpiralVolucer\Tests\Grpc;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Sailantis\SpiralVolucer\Grpc\GrpcDispatcher;
use Sailantis\SpiralVolucer\Grpc\GrpcWorker;
use Sailantis\SpiralVolucer\Tests\TestHttp;
use Sailantis\SpiralVolucer\WorkerRunner;
use Spiral\Core\Container;
use Volucer\Frame;
use Volucer\GrpcResponse;
use Volucer\Header;
use Volucer\MessageType;
use Volucer\Request as VolucerRequest;
use Volucer\Worker;

/**
 * gRPC through the real worker loop.
 *
 * The SDK's own suite tests the framing and the dispatch. What is specific to this bridge is that
 * a call runs in a scope of its own inside the same container a page request uses — a property of
 * the container and of the bytes, so both are asserted against Spiral's own `Container`.
 */
final class GrpcWorkerTest extends TestCase
{
    /** Frame one message, as a gRPC client does. */
    private static function message(string $payload): string
    {
        return "\x00" . pack('N', strlen($payload)) . $payload;
    }

    /**
     * The metadata a call arrives with.
     *
     * @return array<string, mixed>
     */
    private static function callMetadata(string $uri): array
    {
        return [
            'method' => 'POST',
            'uri' => $uri,
            'protocol' => 'HTTP/2',
            'headers' => [
                ['content-type', 'application/grpc+proto'],
                ['te', 'trailers'],
                ['x-tenant', 'acme'],
            ],
            'remote_addr' => '127.0.0.1',
            'script_filename' => '/srv/app/public/worker.php',
            'https' => false,
        ];
    }

    /**
     * A runner over Spiral's own HTTP dispatcher, which the end-to-end test in this suite already
     * builds, plus the gRPC half.
     *
     * @param array<string, class-string> $services
     */
    private static function runner(array $services, ?Container $container = null): WorkerRunner
    {
        $container ??= new Container();
        [$http] = TestHttp::build(
            static fn (\Psr\Http\Message\ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
                => (new \Nyholm\Psr7\Factory\Psr17Factory())->createResponse(404),
        );

        return new WorkerRunner(
            $http,
            $container,
            grpcDispatcher: GrpcDispatcher::create($container, $services),
        );
    }

    /**
     * Drive one wire exchange through the runner and decode every RESPONSE.
     *
     * @param list<array{metadata: array<string, mixed>, body?: string}> $calls
     * @return list<array{status: int, headers: array<string, string>, body: string}>
     */
    private static function drive(WorkerRunner $runner, array $calls): array
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');

        $wire = (new Frame(MessageType::HELLO, 0, json_encode(
            ['protocol_version' => Header::PROTOCOL_VERSION],
            JSON_THROW_ON_ERROR,
        ), Header::FLAG_LAST))->encode();

        foreach ($calls as $call) {
            $body = $call['body'] ?? '';

            $wire .= (new Frame(MessageType::REQUEST, 1, json_encode(
                $call['metadata'] + ['body_len' => strlen($body)],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
            ), Header::FLAG_LAST))->encode();

            if ($body !== '') {
                $wire .= (new Frame(MessageType::BODY, 1, $body, Header::FLAG_LAST))->encode();
            }
        }

        fwrite($in, $wire);
        rewind($in);

        $runner->run(new Worker($in, $out, fopen('php://memory', 'w+')));

        rewind($out);
        $raw = (string) stream_get_contents($out);

        $answers = [];
        $offset = 0;

        while ($offset + Header::HEADER_LEN <= strlen($raw)) {
            $header = Header::decode(substr($raw, $offset, Header::HEADER_LEN));
            $offset += Header::HEADER_LEN;
            $payload = substr($raw, $offset, $header->payloadLen);
            $offset += $header->payloadLen;

            if ($header->messageType === MessageType::RESPONSE) {
                /** @var array{status: int, headers: list<array{0: string, 1: string}>} $head */
                $head = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);

                $headers = [];
                foreach ($head['headers'] as [$name, $value]) {
                    $headers[strtolower($name)] = $value;
                }

                $answers[] = ['status' => $head['status'], 'headers' => $headers, 'body' => ''];
            } elseif ($header->messageType === MessageType::BODY) {
                $answers[count($answers) - 1]['body'] .= $payload;
            }
        }

        return $answers;
    }

    public function test_a_call_is_answered_with_a_framed_reply(): void
    {
        $runner = self::runner(['greeter.Greeter' => EchoService::class]);

        $answers = self::drive($runner, [[
            'metadata' => self::callMetadata('/greeter.Greeter/SayHello'),
            'body' => self::message('ada'),
        ]]);

        self::assertCount(1, $answers);
        self::assertSame(200, $answers[0]['status'], 'a gRPC reply is an HTTP 200 whatever the outcome');
        self::assertSame('0', $answers[0]['headers']['grpc-status'] ?? null);
        self::assertSame('application/grpc+proto', $answers[0]['headers']['content-type'] ?? null);
        self::assertArrayNotHasKey('grpc-message', $answers[0]['headers'], 'a success has nothing to say');

        $reply = new FakeMessage();
        $reply->mergeFromString(substr($answers[0]['body'], 5));

        self::assertSame('hello:ada', $reply->payload);
    }

    public function test_a_call_to_an_unregistered_method_is_unimplemented(): void
    {
        $runner = self::runner(['greeter.Greeter' => EchoService::class]);

        $answers = self::drive($runner, [[
            'metadata' => self::callMetadata('/greeter.Greeter/Nope'),
        ]]);

        self::assertSame(200, $answers[0]['status']);
        self::assertSame(
            (string) GrpcResponse::UNIMPLEMENTED,
            $answers[0]['headers']['grpc-status'] ?? null,
        );
        self::assertStringContainsString('Nope', $answers[0]['headers']['grpc-message'] ?? '');
        self::assertSame('', $answers[0]['body']);
    }

    public function test_an_exception_becomes_internal_and_is_not_leaked_to_the_client(): void
    {
        // The logger seam is what makes the failure diagnosable at all: a client reads only a
        // status, so without a second channel the exception would vanish.
        $container = new Container();
        $container->bind(LoggerInterface::class, new NullLogger());

        $runner = self::runner(['greeter.Greeter' => FailingService::class], $container);

        $answers = self::drive($runner, [[
            'metadata' => self::callMetadata('/greeter.Greeter/Boom'),
        ]]);

        self::assertSame((string) GrpcResponse::INTERNAL, $answers[0]['headers']['grpc-status'] ?? null);
        self::assertStringNotContainsString(
            'kaboom',
            $answers[0]['headers']['grpc-message'] ?? '',
            'an exception message is as likely to hold a connection string as an explanation',
        );
    }

    public function test_an_http_request_still_reaches_the_dispatcher(): void
    {
        // The same loop serves both protocols, so a page request must not be intercepted by the
        // gRPC handler — that is what makes one worker serve both.
        $runner = self::runner(['greeter.Greeter' => EchoService::class]);

        $answers = self::drive($runner, [[
            'metadata' => [
                'method' => 'GET',
                'uri' => '/nope',
                'protocol' => 'HTTP/1.1',
                'headers' => [['Host', 'example.test']],
                'remote_addr' => '127.0.0.1',
                'script_filename' => '/srv/app/public/worker.php',
                'https' => false,
            ],
        ]]);

        self::assertArrayNotHasKey('grpc-status', $answers[0]['headers'], 'this was answered as a page');
        self::assertSame(404, $answers[0]['status']);
    }

    public function test_a_call_runs_in_a_scope_of_its_own(): void
    {
        // The property the bridge adds, asserted from the outside: the dispatch runs inside a
        // scope, and that scope is named `grpc` — not `http`, because a call is not a page and
        // must not inherit the bindings `CurrentRequest` lives in.
        $container = new Container();
        $spy = new ScopeSpy($container);

        $worker = new GrpcWorker(
            GrpcDispatcher::create($container, ['greeter.Greeter' => EchoService::class]),
            $spy,
        );

        $answer = $worker->answer(new VolucerRequest(
            method: 'POST',
            uri: '/greeter.Greeter/SayHello',
            protocol: 'HTTP/2',
            headers: ['content-type' => 'application/grpc+proto', 'te' => 'trailers'],
            remoteAddr: '127.0.0.1',
            scriptFilename: '',
            https: false,
            body: self::message('ada'),
        ));

        self::assertTrue($answer->isOk());
        self::assertSame([GrpcWorker::SCOPE], $spy->scopes, 'exactly one scope, named grpc');
        self::assertSame('grpc', GrpcWorker::SCOPE);
    }

    public function test_a_handler_is_resolved_once_and_not_per_call(): void
    {
        $container = new Container();
        $handler = new EchoService();
        $container->bind(EchoService::class, $handler);

        $runner = self::runner(['greeter.Greeter' => EchoService::class], $container);

        self::drive($runner, [
            ['metadata' => self::callMetadata('/greeter.Greeter/SayHello'), 'body' => self::message('one')],
            ['metadata' => self::callMetadata('/greeter.Greeter/SayHello'), 'body' => self::message('two')],
        ]);

        self::assertSame(['one', 'two'], $handler->seen, 'both calls reached the same instance');
    }
}
