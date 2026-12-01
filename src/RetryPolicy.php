<?php

declare(strict_types=1);

namespace Elevate;

use Elevate\Exception\InvalidConfigException;

/**
 * How the SDK sends a failed request again: how often, and how long it waits before each retry.
 *
 * The wait before the first retry is `initialDelaySeconds`. Each later wait is the previous one times `factor`, up to
 * `maxDelaySeconds`. The SDK then moves each wait by a random share of it, up to `jitter` either way.
 */
final readonly class RetryPolicy
{
    /**
     * @param int   $retries             the retries of one request after its first attempt; 0 sends each request once
     * @param float $initialDelaySeconds the wait before the first retry
     * @param float $maxDelaySeconds     the longest wait, before the jitter
     * @param float $factor              what each wait grows by: 2 doubles it
     * @param float $jitter              the share of a wait that the SDK adds or takes away at random, from 0 to 1
     */
    public function __construct(
        public int $retries = 3,
        public float $initialDelaySeconds = 1.0,
        public float $maxDelaySeconds = 60.0,
        public float $factor = 2.0,
        public float $jitter = 0.5,
    ) {
        if ($retries < 0) {
            throw new InvalidConfigException('The retries of the retry policy are negative.');
        }
        if ($initialDelaySeconds < 0) {
            throw new InvalidConfigException('The initial delay of the retry policy is negative.');
        }
        if ($maxDelaySeconds < $initialDelaySeconds) {
            throw new InvalidConfigException('The maximum delay of the retry policy is below its initial delay.');
        }
        if ($factor < 1) {
            throw new InvalidConfigException('The factor of the retry policy is below 1.');
        }
        if ($jitter < 0 || $jitter > 1) {
            throw new InvalidConfigException('The jitter of the retry policy is not between 0 and 1.');
        }
    }

    /**
     * Returns the wait before a retry.
     *
     * @param int   $retry  the number of the retry, from 1
     * @param float $random a random number from 0 to 1, which places the wait within the jitter
     */
    public function delaySeconds(int $retry, float $random): float
    {
        $delay = min($this->maxDelaySeconds, $this->initialDelaySeconds * $this->factor ** ($retry - 1));

        return $delay * (1 + $this->jitter * (2 * $random - 1));
    }
}
