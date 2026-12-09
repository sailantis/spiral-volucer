<?php

declare(strict_types=1);

namespace Sailantis\SpiralVolucer;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Container\ContainerInterface;
use Sailantis\SpiralVolucer\Grpc\GrpcWorker;
use Spiral\Core\Scope;
use Spiral\Core\ScopeInterface;
use Spiral\Http\Http;
use Volucer\Grpc\ServiceDispatcher;
use Volucer\Request as VolucerRequest;
use Volucer\Response as VolucerResponse;
use Volucer\Worker;
use Throwable;

/**
 * Serve a Spiral application from a volucer worker.
 *
 * Spiral is the framework where a worker fits closest, and the reason is a first-class feature
 * rather than an accident: **`ContainerInterface::runScope()` is the per-request isolation
 * primitive the protocol asks for.** Everything the framework creates inside a scope — the PSR-7
 * request, its bindings, every resolved instance — is discarded when the scope ends, and the
 * outer container keeps only what is genuinely application-scoped. RoadRunner support is why that
 * exists, so this class does not invent a reset; it uses the one the framework has.
 *
 * ```php
 * $container = $app->getContainer();                       // whatever boots your Spiral app
 * (new WorkerRunner($container->get(Http::class), $container))->run();
 * ```
 *
 * ## What the scope replaces, and what it does not
 *
 * - **Replaced:** per-request bindings, resolved instances, `CurrentRequest`, session state — all
 *   of it ends with the scope, including on an exception.
 * - **Not replaced, and cleared here:** `$_SERVER`, `$_COOKIE`, `$_GET`, `$_POST`, `$_FILES` and
 *   `$_REQUEST`. A few Spiral middleware read them directly, PHP leaves them behind, and the
 *   superglobals are process state rather than scope state.
 * - **Not touched:** the outer container's singletons. That is deliberate and it is the point of
 *   the worker model — a warm container is what the deployment is buying.
 *
 * ## gRPC
 *
 * The same loop answers gRPC calls, because volucer picks a protocol by content type rather than
 * by a second process or port. A call gets a scope of its own named `grpc` — not `http`, because
 * it is not a page request and has no PSR-7 request to bind — so nothing it resolves outlives it.
 */
final class WorkerRunner
{
    private readonly RequestFactory $requests;

    /** The gRPC half, built on first use so it can carry this runner's scope. */
    private ?GrpcWorker $grpc = null;

    /**
     * `$container` is typed as both interfaces because the two methods this class uses live on
     * different ones: `runScope()` is Spiral's `ScopeInterface`, and `get()` is PSR-11's. Spiral's
     * own `Container` implements both, and a narrower type would force a cast at every call site.
     *
     * @param ServiceDispatcher|null $grpcDispatcher The application's gRPC services, or null for a
     *                                                worker that serves none.
     */
    public function __construct(
        private readonly Http $http,
        private readonly ScopeInterface&ContainerInterface $container,
        ?RequestFactory $requests = null,
        private readonly ?ServiceDispatcher $grpcDispatcher = null,
    ) {
        $this->requests = $requests ?? new RequestFactory();
    }

    /**
     * The gRPC half, wired to this runner's container.
     *
     * Null when the application registered no dispatcher. A call gets a scope of its own named
     * `grpc` — see {@see GrpcWorker} for why it is not `http` — so nothing the call resolves
     * outlives it, and nothing a page request left behind reaches it.
     */
    public function grpc(): ?GrpcWorker
    {
        if ($this->grpcDispatcher === null) {
            return null;
        }

        return $this->grpc ??= new GrpcWorker($this->grpcDispatcher, $this->container);
    }

    /**
     * Serve requests until the server closes the channel.
     *
     * A gRPC call is identified by its content type, so both protocols share this one loop; the
     * registration below only decides who answers a call.
     */
    public function run(?Worker $worker = null): void
    {
        $worker ??= Worker::connect();

        $this->grpc()?->register($worker);

        $worker->run(function (VolucerRequest $request, Worker $worker): VolucerResponse {
            try {
                return $this->dispatch($request);
            } catch (Throwable $error) {
                // One bad request must not cost the worker. Reported through the SDK's log
                // frame, which is the supported way to say something outside a request, and the
                // exception's own message so an operator can see what happened.
                $worker->emitLog(
                    'unhandled ' . $error::class . ': ' . $error->getMessage(),
                    'error',
                );

                return new VolucerResponse(
                    500,
                    [['Content-Type', 'text/plain; charset=utf-8']],
                    "Internal Server Error\n",
                );
            } finally {
                self::clearSuperglobals();
            }
        });
    }

    /**
     * Run one request through Spiral's HTTP dispatcher, inside a scope.
     *
     * Public and free of I/O so the pipeline — and the isolation it provides — can be tested
     * without a pipe.
     */
    public function dispatch(VolucerRequest $request): VolucerResponse
    {
        $psr = $this->requests->create($request);

        self::populateSuperglobals($psr, $request);

        /** @var ResponseInterface $response */
        $response = $this->container->runScope(
            // The scope is named `http` because Spiral's own HTTP services are declared
            // `#[Scope('http')]` — `CurrentRequest` among them. A differently named scope would
            // still isolate the request, but `CurrentRequest` would resolve to the root's unset
            // instance and any middleware reading "the current request" would see null.
            new Scope(name: 'http', bindings: [
                ServerRequestInterface::class => $psr,
            ]),
            fn (): ResponseInterface => $this->http->handle($psr),
        );

        return self::toVolucerResponse($response);
    }

    /**
     * A PSR-7 response as the SDK's.
     *
     * `getHeaders()` returns `list<string>` per name, which is what the wire wants: two
     * `Set-Cookie` headers are two cookies, and joining them would silently break a session.
     */
    public static function toVolucerResponse(ResponseInterface $response): VolucerResponse
    {
        $headers = [];
        foreach ($response->getHeaders() as $name => $values) {
            foreach ($values as $value) {
                $headers[] = [(string) $name, (string) $value];
            }
        }

        $body = $response->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }

        return new VolucerResponse($response->getStatusCode(), $headers, $body->getContents());
    }

    /**
     * Mirror the request into the superglobals a SAPI would have filled.
     *
     * Not decoration: Spiral's session middleware, and several community packages, read `$_COOKIE`
     * and `$_SERVER` directly rather than through the PSR-7 request. A bridge that populated only
     * the PSR-7 side would work for a plain route and break the moment a session was involved.
     */
    private static function populateSuperglobals(ServerRequestInterface $psr, VolucerRequest $request): void
    {
        $_SERVER = RequestFactory::serverParams($request);
        $_GET = $psr->getQueryParams();
        $_POST = is_array($psr->getParsedBody()) ? $psr->getParsedBody() : [];
        $_COOKIE = $psr->getCookieParams();
        $_FILES = [];
        $_REQUEST = $_GET + $_POST;
    }

    /**
     * Reset what a SAPI would have discarded with the process.
     *
     * The scope has already discarded everything the container created; these are process state
     * and outlive it.
     */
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
