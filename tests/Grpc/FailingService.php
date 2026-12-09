<?php

declare(strict_types=1);

namespace Sailantis\SpiralVolucer\Tests\Grpc;

use Volucer\Grpc\Context;

/**
 * A handler that always fails, for the exception-to-status mapping.
 */
final class FailingService
{
    public function Boom(Context $ctx, FakeMessage $in): FakeMessage
    {
        throw new \RuntimeException('kaboom');
    }
}
