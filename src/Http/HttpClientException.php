<?php

declare(strict_types=1);

namespace Elevate\Http;

/**
 * An HttpClient throws it when no response arrives. The SDK reports it as a TransportException.
 */
class HttpClientException extends \RuntimeException
{
    /**
     * @param bool $isConnectFailure whether the client failed before it sent any of the request, such as when the host
     *                               does not resolve or refuses the connection; `ApiClient` and `MediaFileUpload`
     *                               then send the request again, whatever it does, as the RetryPolicy allows
     */
    public function __construct(string $message = '', int $code = 0, ?\Throwable $previous = null, public readonly bool $isConnectFailure = false)
    {
        parent::__construct($message, $code, $previous);
    }
}
