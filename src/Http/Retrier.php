<?php

declare(strict_types=1);

namespace Elevate\Http;

use Elevate\RetryPolicy;

/**
 * Sends a request again when it failed in a way that another attempt can cure.
 *
 * @internal
 */
final class Retrier
{
    private const int TOO_MANY_REQUESTS = 429;
    private const array FAILURE_STATUS_CODES = [500, 502, 503, 504];

    /**
     * Sends a request until a response arrives that no retry can better, or the policy allows no further retry.
     *
     * - It always retries a failure to connect and a 429: the server did not act on either.
     * - It retries any other failure in transit, and a status of 500, 502, 503 or 504, only for an idempotent request:
     *   the server may have acted on the first attempt.
     * - It never retries a request that the client refused to send: the next attempt fails the same way.
     * - It waits at least as long as the `Retry-After` header of the response says. It returns the response without a
     *   retry when the header asks for more than the longest wait of the policy.
     *
     * @param bool                 $isIdempotent whether a second copy of the request has no further effect
     * @param \Closure(): Response $send
     *
     * @throws HttpClientException when the last attempt failed in transit
     */
    public static function send(RetryPolicy $policy, bool $isIdempotent, \Closure $send): Response
    {
        for ($retry = 1;; ++$retry) {
            $retryAfterSeconds = 0.0;
            try {
                $response = $send();
                $retryAfterSeconds = self::retryAfterSeconds($response);
                $isRetryable = self::TOO_MANY_REQUESTS === $response->statusCode
                    || ($isIdempotent && \in_array($response->statusCode, self::FAILURE_STATUS_CODES, true));
                if (!$isRetryable || $retry > $policy->retries || $retryAfterSeconds > $policy->maxDelaySeconds) {
                    return $response;
                }
            } catch (HttpClientException $exception) {
                $isRetryable = !$exception instanceof InvalidRequestException && ($isIdempotent || $exception->isConnectFailure);
                if (!$isRetryable || $retry > $policy->retries) {
                    throw $exception;
                }
            }
            usleep((int) round(max($retryAfterSeconds, $policy->delaySeconds($retry, mt_rand() / mt_getrandmax())) * 1_000_000));
        }
    }

    /**
     * Returns the wait that the `Retry-After` header asks for, which is a number of seconds or an HTTP date.
     */
    private static function retryAfterSeconds(Response $response): float
    {
        $value = trim($response->header('Retry-After') ?? '');
        if (ctype_digit($value)) {
            return (float) $value;
        }
        $time = strtotime($value);

        return false === $time ? 0.0 : (float) max(0, $time - time());
    }
}
