<?php

declare(strict_types=1);

namespace Elevate\Api;

use Elevate\Auth\SystemClock;
use Elevate\Auth\Tokens;
use Elevate\Clock;
use Elevate\Config;
use Elevate\Http\CurlHttpClient;
use Elevate\Http\HttpClient;
use Elevate\RetryPolicy;

/**
 * Calls the elevate.io API for one connection, and refreshes that connection's access token when it has to.
 *
 * The Operations class holds the operations of the API, grouped as in `$apiClient->teams->getTeam($teamId)`.
 *
 * The client sends a failed request again, as the RetryPolicy of the Config says:
 * - a call that reads, after a failure in transit and after a status of 429, 500, 502, 503 or 504;
 * - a call that writes, only after a failure to connect and after a 429. After any other failure elevate.io may have
 *   acted on it;
 * - a call that writes and that the specification marks as idempotent, as a call that reads.
 */
final class ApiClient extends Operations
{
    private readonly Transport $transport;

    /**
     * To refresh a connection in one process at a time, pass `$aroundRefresh`. Take a lock in it and read the stored
     * tokens. Return them when another process has replaced the tokens that the client holds. Otherwise return
     * `$refresh($storedTokens)`, which refreshes and calls `$onRefresh`.
     *
     * @param Tokens                                                    $tokens        the stored tokens of the connection; an access token that is empty
     *                                                                                 or outside visible ASCII counts as expired
     * @param \Closure(Tokens): void                                    $onRefresh     stores the tokens of each refresh in place of the previous ones;
     *                                                                                 the previous refresh token stops working after 60 seconds
     * @param (\Closure(Tokens, \Closure(Tokens): Tokens): Tokens)|null $aroundRefresh runs in place of each refresh, with the tokens that the client
     *                                                                                 holds and the `$refresh` function; the client then holds the
     *                                                                                 tokens that it returns
     */
    public function __construct(
        private readonly Config $config,
        #[\SensitiveParameter]
        Tokens $tokens,
        \Closure $onRefresh,
        ?HttpClient $httpClient = null,
        ?Clock $clock = null,
        ?\Closure $aroundRefresh = null,
    ) {
        $this->transport = new Transport(
            $config,
            $tokens,
            $onRefresh,
            $httpClient ?? new CurlHttpClient(),
            $clock ?? new SystemClock(),
            $aroundRefresh,
        );
        parent::__construct($this->transport);
    }

    /**
     * Returns the tokens that the client holds now: the constructor's, or those of the latest refresh.
     */
    public function tokens(): Tokens
    {
        return $this->transport->tokens();
    }

    /**
     * Returns how the client sends a failed request again.
     *
     * @internal
     */
    public function retryPolicy(): RetryPolicy
    {
        return $this->config->retryPolicy;
    }

    /**
     * Omits the tokens: var_dump and print_r print what this method returns.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['apiUrl' => $this->config->apiUrl];
    }
}
