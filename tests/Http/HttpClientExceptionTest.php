<?php

declare(strict_types=1);

namespace Elevate\Tests\Http;

use Elevate\Http\HttpClientException;
use PHPUnit\Framework\TestCase;

final class HttpClientExceptionTest extends TestCase
{
    public function testTakesTheArgumentsOfARuntimeException(): void
    {
        $previous = new \RuntimeException('socket closed');

        $exception = new HttpClientException('Connection reset', 104, $previous);

        self::assertSame('Connection reset', $exception->getMessage());
        self::assertSame(104, $exception->getCode());
        self::assertSame($previous, $exception->getPrevious());
        self::assertFalse($exception->isConnectFailure);
    }

    public function testMarksAFailureToConnect(): void
    {
        self::assertTrue((new HttpClientException('Could not connect', isConnectFailure: true))->isConnectFailure);
    }
}
