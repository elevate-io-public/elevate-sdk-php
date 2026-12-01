<?php

declare(strict_types=1);

namespace Elevate\Tests;

use Elevate\Exception\InvalidConfigException;
use Elevate\RetryPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RetryPolicyTest extends TestCase
{
    public function testRetriesThreeTimesByDefault(): void
    {
        self::assertSame(3, (new RetryPolicy())->retries);
    }

    public function testDoublesTheDelayUpToTheMaximum(): void
    {
        $policy = new RetryPolicy(retries: 8, maxDelaySeconds: 60.0);

        // A random number of one half leaves the delay where it is.
        self::assertSame([1.0, 2.0, 4.0, 8.0, 16.0, 32.0, 60.0, 60.0], array_map(
            static fn (int $retry): float => $policy->delaySeconds($retry, 0.5),
            range(1, 8),
        ));
    }

    public function testMovesTheDelayWithinTheJitter(): void
    {
        $policy = new RetryPolicy(initialDelaySeconds: 2.0, jitter: 0.25);

        self::assertSame(3.0, $policy->delaySeconds(2, 0.0));
        self::assertSame(5.0, $policy->delaySeconds(2, 1.0));
    }

    public function testWaitsNoTimeWithoutAnInitialDelay(): void
    {
        self::assertSame(0.0, (new RetryPolicy(initialDelaySeconds: 0.0))->delaySeconds(3, 1.0));
    }

    /**
     * @return iterable<string, array{\Closure(): RetryPolicy}>
     */
    public static function invalidPolicies(): iterable
    {
        yield 'negative retries' => [static fn () => new RetryPolicy(retries: -1)];
        yield 'a negative initial delay' => [static fn () => new RetryPolicy(initialDelaySeconds: -0.1)];
        yield 'a maximum delay below the initial delay' => [static fn () => new RetryPolicy(initialDelaySeconds: 2.0, maxDelaySeconds: 1.0)];
        yield 'a factor below one' => [static fn () => new RetryPolicy(factor: 0.5)];
        yield 'a negative jitter' => [static fn () => new RetryPolicy(jitter: -0.1)];
        yield 'a jitter above one' => [static fn () => new RetryPolicy(jitter: 1.1)];
    }

    /**
     * @param \Closure(): RetryPolicy $build
     */
    #[DataProvider('invalidPolicies')]
    public function testRefusesAnInvalidPolicy(\Closure $build): void
    {
        $this->expectException(InvalidConfigException::class);

        $build();
    }
}
