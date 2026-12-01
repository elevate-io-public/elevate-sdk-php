<?php

declare(strict_types=1);

namespace Elevate\Tests\Http;

use Elevate\Http\HttpClientException;
use Elevate\Http\InvalidRequestException;
use Elevate\Http\Request;
use Elevate\Http\Response;
use Elevate\Http\Retrier;
use Elevate\RetryPolicy;
use Elevate\Tests\RecordingHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RetrierTest extends TestCase
{
    private RecordingHttpClient $httpClient;

    protected function setUp(): void
    {
        $this->httpClient = new RecordingHttpClient();
    }

    /**
     * @return iterable<string, array{bool, int|HttpClientException}>
     */
    public static function retriedFailures(): iterable
    {
        yield 'a failure to connect, for any request' => [false, new HttpClientException('Could not connect', isConnectFailure: true)];
        yield 'a 429, for any request' => [false, 429];
        yield 'a failure in transit, for an idempotent request' => [true, new HttpClientException('Connection reset')];
        yield 'a 500, for an idempotent request' => [true, 500];
        yield 'a 502, for an idempotent request' => [true, 502];
        yield 'a 503, for an idempotent request' => [true, 503];
        yield 'a 504, for an idempotent request' => [true, 504];
    }

    #[DataProvider('retriedFailures')]
    public function testSendsTheRequestAgainAfter(bool $isIdempotent, int|HttpClientException $failure): void
    {
        $this->willFail($failure);
        $this->willFail($failure);
        $this->httpClient->willReturn(200, 'done');

        $response = $this->send(3, $isIdempotent);

        self::assertSame('done', $response->body);
        self::assertCount(3, $this->httpClient->requests);
    }

    /**
     * @return iterable<string, array{bool, int}>
     */
    public static function finalResponses(): iterable
    {
        yield 'a 500, for a request that is not idempotent' => [false, 500];
        yield 'a 503, for a request that is not idempotent' => [false, 503];
        yield 'a 501' => [true, 501];
        yield 'a 400' => [true, 400];
        yield 'a 403' => [true, 403];
    }

    #[DataProvider('finalResponses')]
    public function testReturnsWithoutARetry(bool $isIdempotent, int $statusCode): void
    {
        $this->httpClient->willReturn($statusCode, '');

        self::assertSame($statusCode, $this->send(3, $isIdempotent)->statusCode);
        self::assertCount(1, $this->httpClient->requests);
    }

    public function testThrowsAFailureInTransitOfARequestThatIsNotIdempotent(): void
    {
        $failure = new HttpClientException('Connection reset');
        $this->httpClient->willThrow($failure);

        try {
            $this->send(3, false);
            self::fail('The request succeeded.');
        } catch (HttpClientException $exception) {
            self::assertSame($failure, $exception);
            self::assertCount(1, $this->httpClient->requests);
        }
    }

    public function testThrowsARequestThatTheClientRefusedWithoutARetry(): void
    {
        $failure = new InvalidRequestException('The request has no method or no URL.');
        $this->httpClient->willThrow($failure);

        try {
            $this->send(3, true);
            self::fail('The request succeeded.');
        } catch (HttpClientException $exception) {
            self::assertSame($failure, $exception);
            self::assertCount(1, $this->httpClient->requests);
        }
    }

    public function testWaitsBeforeEachRetryAsThePolicySays(): void
    {
        $this->httpClient->willReturn(503, '');
        $this->httpClient->willReturn(503, '');
        $this->httpClient->willReturn(200, '');
        $start = hrtime(true);

        Retrier::send(
            new RetryPolicy(2, initialDelaySeconds: 0.02, jitter: 0.0),
            true,
            fn (): Response => $this->httpClient->send(new Request('GET', 'https://api.example.test')),
        );

        // The waits are 0.02 and 0.04 seconds.
        self::assertGreaterThanOrEqual(0.06, (hrtime(true) - $start) / 1_000_000_000);
    }

    public function testWaitsAsLongAsTheRetryAfterHeaderSays(): void
    {
        $this->httpClient->willReturn(429, '', ['Retry-After' => '1']);
        $this->httpClient->willReturn(200, '');
        $start = hrtime(true);

        $this->send(1, false);

        self::assertGreaterThanOrEqual(1.0, (hrtime(true) - $start) / 1_000_000_000);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function retryAfterHeadersWithoutAWait(): iterable
    {
        yield 'zero seconds' => ['0'];
        yield 'a date in the past' => ['Wed, 21 Oct 2015 07:28:00 GMT'];
        yield 'a value that is neither seconds nor a date' => ['soon'];
    }

    #[DataProvider('retryAfterHeadersWithoutAWait')]
    public function testWaitsAsThePolicySaysAfterARetryAfterHeaderOf(string $retryAfter): void
    {
        $this->httpClient->willReturn(429, '', ['Retry-After' => $retryAfter]);
        $this->httpClient->willReturn(200, 'done');

        self::assertSame('done', $this->send(1, false)->body);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function retryAfterHeadersPastTheLongestWait(): iterable
    {
        yield 'seconds' => ['61'];
        yield 'a date' => [gmdate('D, d M Y H:i:s \\G\\M\\T', time() + 3600)];
    }

    #[DataProvider('retryAfterHeadersPastTheLongestWait')]
    public function testReturnsWithoutARetryWhenTheRetryAfterHeaderAsksForMoreThanTheLongestWaitOfThePolicy(string $retryAfter): void
    {
        $this->httpClient->willReturn(429, '', ['Retry-After' => $retryAfter]);

        self::assertSame(429, $this->send(3, false)->statusCode);
        self::assertCount(1, $this->httpClient->requests);
    }

    public function testReturnsTheLastResponseAfterTheRetriesOfThePolicy(): void
    {
        $this->httpClient->willReturn(503, 'first');
        $this->httpClient->willReturn(503, 'second');
        $this->httpClient->willReturn(503, 'third');

        self::assertSame('third', $this->send(2, true)->body);
    }

    public function testThrowsTheLastFailureAfterTheRetriesOfThePolicy(): void
    {
        $this->httpClient->willThrow(new HttpClientException('first'));
        $this->httpClient->willThrow(new HttpClientException('second'));

        $this->expectExceptionMessage('second');

        $this->send(1, true);
    }

    public function testSendsTheRequestOnceWithoutRetries(): void
    {
        $this->httpClient->willReturn(503, '');

        self::assertSame(503, $this->send(0, true)->statusCode);
        self::assertCount(1, $this->httpClient->requests);
    }

    private function send(int $retries, bool $isIdempotent): Response
    {
        return Retrier::send(
            new RetryPolicy($retries, initialDelaySeconds: 0.0),
            $isIdempotent,
            fn (): Response => $this->httpClient->send(new Request('GET', 'https://api.example.test')),
        );
    }

    private function willFail(int|HttpClientException $failure): void
    {
        if ($failure instanceof HttpClientException) {
            $this->httpClient->willThrow($failure);
        } else {
            $this->httpClient->willReturn($failure, '');
        }
    }
}
