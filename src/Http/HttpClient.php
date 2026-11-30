<?php

declare(strict_types=1);

namespace Elevate\Http;

/**
 * Sends the requests of the SDK. Implement it to send them through your own HTTP client.
 */
interface HttpClient
{
    /**
     * Returns the response whatever its status, with its headers, and does not follow a redirect.
     *
     * The request carries credentials: do not log its headers or its body.
     *
     * When the request has a `file`, the body is that range of the file. Read it from the file as you send it: a part
     * of an upload is at least 64 MiB.
     *
     * @throws HttpClientException when no response arrives
     */
    public function send(Request $request): Response;
}
