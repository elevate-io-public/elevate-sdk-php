<?php

declare(strict_types=1);

namespace Elevate\Http;

/**
 * Sends the requests with the curl extension.
 */
final readonly class CurlHttpClient implements HttpClient
{
    // The curl errors of a request that never left: no proxy or host resolved, no connection, no TLS handshake.
    private const array CONNECT_ERRORS = [\CURLE_COULDNT_RESOLVE_PROXY, \CURLE_COULDNT_RESOLVE_HOST, \CURLE_COULDNT_CONNECT, \CURLE_SSL_CONNECT_ERROR];

    public function __construct(
        private int $timeoutSeconds = 30,
        private int $connectTimeoutSeconds = 10,
    ) {
    }

    public function send(#[\SensitiveParameter] Request $request): Response
    {
        if ('' === $request->method || '' === $request->url) {
            throw new InvalidRequestException('The request has no method or no URL.');
        }
        // Stops curl from waiting for "100 Continue" before it sends a body over 1024 bytes.
        $headers = ['Expect:'];
        foreach ($request->headers as $name => $value) {
            // Refuses a line break: it would add a header to the request.
            if (1 === preg_match('/[\r\n]/', $name.$value)) {
                throw new InvalidRequestException(\sprintf('The request header "%s" contains a line break.', addcslashes($name, "\r\n")));
            }
            $headers[] = $name.': '.$value;
        }

        $responseHeaders = [];
        $handle = curl_init();
        curl_setopt_array($handle, [
            \CURLOPT_URL => $request->url,
            \CURLOPT_CUSTOMREQUEST => $request->method,
            \CURLOPT_HTTPHEADER => $headers,
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_FOLLOWLOCATION => false,
            // Keeps curl from its other schemes, such as file and ftp. The Config decides which URLs may use http.
            \CURLOPT_PROTOCOLS => \CURLPROTO_HTTP | \CURLPROTO_HTTPS,
            \CURLOPT_SSL_VERIFYPEER => true,
            \CURLOPT_SSL_VERIFYHOST => 2,
            \CURLOPT_CONNECTTIMEOUT => $this->connectTimeoutSeconds,
            \CURLOPT_TIMEOUT => $this->timeoutSeconds,
            \CURLOPT_HEADERFUNCTION => static function (\CurlHandle $handle, string $line) use (&$responseHeaders): int {
                // Starts again at a status line: an interim response, such as 103, comes before the final one.
                if (str_starts_with($line, 'HTTP/')) {
                    $responseHeaders = [];
                } elseif (false !== ($colon = strpos($line, ':'))) {
                    $name = strtolower(trim(substr($line, 0, $colon)));
                    $value = trim(substr($line, $colon + 1));
                    $responseHeaders[$name] = isset($responseHeaders[$name]) ? $responseHeaders[$name].', '.$value : $value;
                }

                return \strlen($line);
            },
        ] + self::bodyOptions($request));

        $body = curl_exec($handle);
        if (!\is_string($body)) {
            throw new HttpClientException(\sprintf('%s (curl error %d)', curl_error($handle), curl_errno($handle)), isConnectFailure: \in_array(curl_errno($handle), self::CONNECT_ERRORS, true));
        }

        return new Response(curl_getinfo($handle, \CURLINFO_RESPONSE_CODE), $responseHeaders, $body);
    }

    /**
     * @return array<int, mixed>
     */
    private static function bodyOptions(#[\SensitiveParameter] Request $request): array
    {
        $file = $request->file;
        if (null === $file) {
            return '' === $request->body ? [] : [\CURLOPT_POSTFIELDS => $request->body];
        }
        if (0 !== fseek($file->handle, $file->offset)) {
            throw new InvalidRequestException('The file of the request body does not seek.');
        }
        $left = $file->length;

        return [
            \CURLOPT_UPLOAD => true,
            \CURLOPT_INFILESIZE => $file->length,
            \CURLOPT_READFUNCTION => static function (\CurlHandle $handle, mixed $stream, int $length) use ($file, &$left): string {
                if ($left < 1 || $length < 1) {
                    return '';
                }
                $piece = (string) fread($file->handle, min($length, $left));
                $left -= \strlen($piece);

                return $piece;
            },
        ];
    }
}
