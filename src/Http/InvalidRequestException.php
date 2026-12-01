<?php

declare(strict_types=1);

namespace Elevate\Http;

/**
 * An HttpClient throws it for a request that it refuses to send. The SDK does not send such a request again.
 */
final class InvalidRequestException extends HttpClientException
{
}
