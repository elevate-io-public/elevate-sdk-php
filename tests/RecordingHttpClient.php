<?php

declare(strict_types=1);

namespace Elevate\Tests;

use Elevate\Http\HttpClient;
use Elevate\Http\HttpClientException;
use Elevate\Http\Request;
use Elevate\Http\Response;

/**
 * Returns queued responses and keeps the requests it received.
 */
final class RecordingHttpClient implements HttpClient
{
    /** @var list<Request> */
    public array $requests = [];

    /** @var list<Response|HttpClientException> */
    private array $queue = [];

    /**
     * @param array<string, mixed> $body
     */
    public function willReturnJson(int $statusCode, array $body): void
    {
        $this->queue[] = new Response($statusCode, [], json_encode($body, \JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, string> $headers
     */
    public function willReturn(int $statusCode, string $body, array $headers = []): void
    {
        $this->queue[] = new Response($statusCode, $headers, $body);
    }

    public function willThrow(HttpClientException $exception): void
    {
        $this->queue[] = $exception;
    }

    public function send(Request $request): Response
    {
        $file = $request->file;
        if (null !== $file) {
            // Keeps the bytes of the file as the body: a test reads what the request would send.
            $request = new Request($request->method, $request->url, $request->headers, (string) stream_get_contents($file->handle, $file->length, $file->offset));
        }
        $this->requests[] = $request;
        $next = array_shift($this->queue) ?? throw new \LogicException('No response is queued.');
        if ($next instanceof HttpClientException) {
            throw $next;
        }

        return $next;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function lastForm(): array
    {
        $request = $this->requests[array_key_last($this->requests) ?? throw new \LogicException('No request was sent.')];
        parse_str($request->body, $form);

        return $form;
    }
}
