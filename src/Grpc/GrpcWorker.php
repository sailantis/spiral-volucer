<?php

declare(strict_types=1);

namespace Sailantis\SpiralVolucer\Grpc;

use Spiral\Core\Scope;
use Spiral\Core\ScopeInterface;
use Volucer\Grpc\ServiceDispatcher;
use Volucer\GrpcResponse;
use Volucer\Request as VolucerRequest;
use Volucer\Response as VolucerResponse;
use Volucer\Worker;

/**
 * The gRPC half of a worker.
 *
 * Volucer serves both protocols from one process: a call is identified by its content type, so
 * registering a handler here is all it takes for a worker that already serves pages to answer
 * calls too. The SDK owns the wire format and the dispatch — unframing, parsing, framing, and
 * mapping an exception to a status — and this class adds the two things only a Spiral bridge can:
 *
 * - **a scope per call**, so anything the call resolved is destroyed with it;
 * - **a last-resort net**, so one broken call cannot cost the worker the calls queued behind it.
 *
 * ## Why the scope is named `grpc`, not `http`
 *
 * The HTTP half runs inside `http` because Spiral declares its HTTP services `#[Scope('http')]` —
 * `CurrentRequest` among them. A call is not an HTTP request: there is no PSR-7 request to bind,
 * and inheriting the previous page's binding would be worse than having none. A separate name
 * gives the call its own container, its own cache and its own lifetime.
 *
 * ## What the scope does not cover
 *
 * A handler is resolved **once**, at registration, because a gRPC service is a fixed contract
 * rather than a set of routes. It is therefore a long-lived service, and what it injects through
 * its constructor is the application's singleton — exactly as for a controller's constructor
 * dependencies. The scope covers everything resolved *during* the call.
 */
final class GrpcWorker
{
    /** The scope name a call runs in, so it can never inherit the HTTP scope's bindings. */
    public const SCOPE = 'grpc';

    /**
     * `$scopes` is Spiral's {@see ScopeInterface}, which is the only method this class needs: a
     * call is a unit of work, not a container lookup, so the dispatcher's resolver does the
     * resolving and every dependency a handler wants comes through its constructor. Null means "no
     * scopes available", which is what a stand-in container in a test is.
     */
    public function __construct(
        private readonly ServiceDispatcher $dispatcher,
        private readonly ?ScopeInterface $scopes = null,
    ) {
    }

    /**
     * Register the gRPC handler on a worker.
     *
     * Separate from {@see run()} so a worker can serve both protocols: the HTTP loop owns
     * `run()`, and this only decides who answers a call.
     */
    public function register(Worker $worker): void
    {
        $worker->onGrpc($this->handler($worker));
    }

    /**
     * Serve gRPC calls *only*, with no HTTP routes.
     *
     * For a process that exists to answer calls. A worker that serves both calls {@see register()}
     * and then runs its HTTP loop instead.
     */
    public function run(?Worker $worker = null): void
    {
        $worker ??= Worker::connect();

        $this->register($worker);

        $worker->run(static fn (VolucerRequest $request): VolucerResponse => new VolucerResponse(
            404,
            [['Content-Type', 'text/plain; charset=utf-8']],
            "this worker serves gRPC calls; an HTTP request reached it because its backend has no\n"
            . 'HTTP route and this process has no HTTP handler' . "\n",
        ));
    }

    /**
     * Answer one call.
     *
     * The dispatcher never throws — every failure becomes a status a client reads — so what the
     * call leaves behind is the scope's, and it is discarded either way.
     */
    public function answer(VolucerRequest $request): GrpcResponse
    {
        $dispatch = fn (): GrpcResponse => $this->dispatcher->handle($request);

        if ($this->scopes === null) {
            return $this->inCall($dispatch);
        }

        /** @var GrpcResponse $answer */
        $answer = $this->scopes->runScope(
            new Scope(name: self::SCOPE),
            fn (): GrpcResponse => $this->inCall($dispatch),
        );

        return $answer;
    }

    /**
     * The closure the SDK calls.
     *
     * The last-resort net is here rather than in {@see answer()} for the same reason it is in the
     * HTTP loop: the dispatcher turns application failures into statuses, so reaching the `catch`
     * means the *bridge* failed, and one broken call must not cost the worker every call behind it.
     *
     * @return \Closure(VolucerRequest, Worker): GrpcResponse
     */
    private function handler(Worker $worker): \Closure
    {
        return function (VolucerRequest $request) use ($worker): GrpcResponse {
            try {
                return $this->answer($request);
            } catch (\Throwable $error) {
                $worker->emitLog(
                    'unhandled gRPC error: ' . $error::class . ': ' . $error->getMessage(),
                    'error',
                );

                return GrpcResponse::fail(
                    GrpcResponse::INTERNAL,
                    'the application failed to answer this call',
                );
            }
        };
    }

    /**
     * Run the dispatch and clear what a SAPI would have discarded with the process.
     *
     * The scope has already discarded everything the container created; the superglobals are
     * process state, outlive any scope, and a handler that read `$_COOKIE` for a session would
     * otherwise leave it behind for the next call.
     *
     * @param callable(): GrpcResponse $dispatch
     */
    private function inCall(callable $dispatch): GrpcResponse
    {
        try {
            return $dispatch();
        } finally {
            self::clearSuperglobals();
        }
    }

    private static function clearSuperglobals(): void
    {
        $_SERVER = [];
        $_GET = [];
        $_POST = [];
        $_COOKIE = [];
        $_FILES = [];
        $_REQUEST = [];
    }
}
