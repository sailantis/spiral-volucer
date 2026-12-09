<?php

declare(strict_types=1);

namespace Sailantis\SpiralVolucer\Tests\Grpc;

use PHPUnit\Framework\TestCase;
use Sailantis\SpiralVolucer\Grpc\ServiceRegistry;
use Volucer\Grpc\ServiceDispatcher;
use Volucer\GrpcResponse;
use Volucer\Request as VolucerRequest;

/**
 * What the registry adds to the SDK's loader.
 *
 * Reading `grpc-services.php`, refusing a file that returns nothing callable, and answering an
 * absent file with an empty dispatcher are all `Volucer\Grpc\ServiceRegistry`'s, and its own suite
 * covers them. What is Spiral's is the dispatcher handed to the loader: its resolver goes through
 * the container, which autowires a class it has never seen.
 */
final class ServiceRegistryTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryRoots = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryRoots as $root) {
            @unlink(rtrim($root, '/\\') . DIRECTORY_SEPARATOR . ServiceRegistry::FILE);
            @rmdir($root);
        }

        $this->temporaryRoots = [];
    }

    /** A throwaway project root containing `grpc-services.php` with the given body. */
    private function projectRoot(string $registrationFile): string
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'spiral-volucer-grpc-' . bin2hex(random_bytes(6));

        if (!mkdir($root, 0777, true) && !is_dir($root)) {
            throw new \RuntimeException('could not create ' . $root);
        }

        file_put_contents(rtrim($root, '/\\') . DIRECTORY_SEPARATOR . ServiceRegistry::FILE, $registrationFile);

        $this->temporaryRoots[] = $root;

        return $root;
    }

    /** The registration file a test registers `EchoService` with. */
    private function registration(): string
    {
        return <<<'PHP'
            <?php

            use Volucer\Grpc\ServiceDispatcher;
            use Sailantis\SpiralVolucer\Tests\Grpc\EchoService;

            return static function (ServiceDispatcher $rpc): void {
                $rpc->service('greeter.Greeter', EchoService::class);
            };
            PHP;
    }

    public function test_the_file_is_the_sdk_s_so_every_adapter_reads_the_same_one(): void
    {
        self::assertSame(\Volucer\Grpc\ServiceRegistry::FILE, ServiceRegistry::FILE);
    }

    public function test_a_registering_file_loads_through_the_sdk_loader(): void
    {
        $dispatcher = ServiceRegistry::load(new \Spiral\Core\Container(), $this->projectRoot($this->registration()));

        self::assertSame(['greeter.Greeter'], $dispatcher->services());
    }

    public function test_a_handler_is_resolved_through_the_container(): void
    {
        // The decision this class exists for. `get()` is used rather than `has()` on purpose:
        // Spiral reports false for a class nobody registered and autowires it anyway, so a binding
        // and a plain class both have to work.
        $container = new \Spiral\Core\Container();
        $handler = new EchoService();
        $container->bind(EchoService::class, $handler);

        $dispatcher = ServiceRegistry::load($container, $this->projectRoot($this->registration()));

        self::assertTrue(self::answer($dispatcher)->isOk());
        self::assertSame(['ada'], $handler->seen, 'the container instance served the call, not a new one');
    }

    public function test_a_handler_the_container_does_not_know_is_autowired(): void
    {
        // The other half: no binding, and the container still builds the class. A fallback to
        // `new` here would bypass that autowiring, and a handler with dependencies would arrive
        // half-built.
        $dispatcher = ServiceRegistry::load(new \Spiral\Core\Container(), $this->projectRoot($this->registration()));

        self::assertTrue(self::answer($dispatcher)->isOk());
    }

    /**
     * One call against the given dispatcher, so a test can assert which handler answered.
     */
    private static function answer(ServiceDispatcher $dispatcher): GrpcResponse
    {
        return $dispatcher->handle(new VolucerRequest(
            method: 'POST',
            uri: '/greeter.Greeter/SayHello',
            protocol: 'HTTP/2',
            headers: ['content-type' => 'application/grpc+proto', 'te' => 'trailers'],
            remoteAddr: '127.0.0.1',
            scriptFilename: '',
            https: false,
            body: "\x00\x00\x00\x00\x03ada",
        ));
    }
}
