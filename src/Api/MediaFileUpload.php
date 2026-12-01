<?php

declare(strict_types=1);

namespace Elevate\Api;

use Elevate\Api\Model\CompletedPart;
use Elevate\Api\Model\CompleteMediaIngestRequest;
use Elevate\Api\Model\CreateMediaIngestPartUrlsRequest;
use Elevate\Api\Model\InitMediaIngestRequest;
use Elevate\Api\Model\MediaIngestStatus;
use Elevate\Api\Model\PartUrl;
use Elevate\Exception\ApiException;
use Elevate\Exception\TokenRequestException;
use Elevate\Exception\TransportException;
use Elevate\Exception\UnexpectedResponseException;
use Elevate\Exception\ValidationException;
use Elevate\Http\CurlHttpClient;
use Elevate\Http\FileRange;
use Elevate\Http\HttpClient;
use Elevate\Http\HttpClientException;
use Elevate\Http\Request;
use Elevate\Http\Response;
use Elevate\Http\Retrier;

/**
 * Uploads one file into a team, chunk by chunk.
 *
 * Call `upload()`. To act between two chunks, call `nextChunk()` until it returns the status of the ingest in its
 * place. elevate.io then processes the file: poll
 * `$apiClient->media->getMediaIngestStatus()` until the status is COMPLETED or FAILED.
 *
 * To continue an upload in another process, store `getMediaId()`. Build the upload again with the same file, call
 * `resume()` with the stored media id, then call `upload()` as before.
 *
 * The upload sends a failed part again, and a failed ingest-complete call, as the RetryPolicy of the Config says.
 *
 * The upload reads each chunk from the file as it sends it, so PHP does not hold a chunk in memory. From a file that
 * does not seek, such as a remote stream, it first copies each chunk into a temporary stream, which PHP keeps on disk.
 */
final class MediaFileUpload
{
    // Allows a slow connection the time to send one part: the default of CurlHttpClient suits an API call.
    private const int PART_TIMEOUT_SECONDS = 3600;

    private readonly HttpClient $httpClient;
    private ?string $mediaId = null;
    /** @var resource */
    private readonly mixed $file;
    private readonly bool $seeks;
    /** @var resource|null the bytes of the chunk in hand, copied from a file that does not seek */
    private mixed $buffer = null;
    private int $bufferedBytes = 0;
    private int $bytesToSkip = 0;
    /** @var int<1, max> */
    private int $chunkSize = 1;
    private int $chunkCount = 0;
    /** @var array<int, PartUrl> the URL of each part that the storage does not hold yet, by part number */
    private array $partUrls = [];
    /** @var list<CompletedPart> */
    private array $parts = [];
    private int $progress = 0;
    private bool $isComplete = false;

    /**
     * @param InitMediaIngestRequest $request    the file: its name, its size in bytes, and the project and the tags
     *                                           of the media
     * @param resource               $file       the open file, such as `fopen($path, 'r')` returns; the upload moves
     *                                           its position and leaves it open; a stream that does not seek stands
     *                                           at the first byte of the file
     * @param HttpClient|null        $httpClient sends the parts to the storage; `ApiClient` sends the API requests
     *
     * @throws \InvalidArgumentException the file is not an open stream
     * @throws ValidationException       the file seeks and has another size than the request; `errors` names `sizeBytes`
     */
    public function __construct(
        private readonly ApiClient $apiClient,
        private readonly string $teamId,
        private readonly InitMediaIngestRequest $request,
        mixed $file,
        ?HttpClient $httpClient = null,
    ) {
        if (!\is_resource($file) || 'stream' !== get_resource_type($file)) {
            throw new \InvalidArgumentException('The file is not an open stream.');
        }
        $this->seeks = stream_get_meta_data($file)['seekable'];
        if ($this->seeks && (fstat($file)['size'] ?? null) !== $request->sizeBytes) {
            throw self::sizeMismatch();
        }
        $this->file = $file;
        $this->httpClient = $httpClient ?? new CurlHttpClient(self::PART_TIMEOUT_SECONDS);
    }

    /**
     * Returns the id of the media that the ingest creates. The first call of it or of `nextChunk()` starts the ingest.
     *
     * @throws ApiException                `errorCode` is `PAYMENT_REQUIRED` when the user's storage has no room for the file
     * @throws ValidationException
     * @throws TokenRequestException
     * @throws TransportException
     * @throws UnexpectedResponseException
     */
    public function getMediaId(): string
    {
        return $this->mediaId ?? $this->start();
    }

    /**
     * Returns the offset of the next byte to send.
     */
    public function getProgress(): int
    {
        return $this->progress;
    }

    /**
     * Continues the upload of the media, in place of starting an ingest: it asks elevate.io which parts the storage
     * holds, and `nextChunk()` then sends the chunks from the first that the storage lacks. When a call throws, the
     * upload has not started: call `resume()` again.
     *
     * A file that does not seek stands at its first byte: `nextChunk()` reads past the chunks that the storage holds.
     *
     * @throws ApiException                `isNotResumable()` when the storage no longer holds the upload, or the ingest is
     *                                     already complete
     * @throws ValidationException         the file has another size than the upload: its number of parts differs, or the
     *                                     storage holds a part before the offset with another size; `errors` names
     *                                     `sizeBytes`
     * @throws TokenRequestException
     * @throws TransportException
     * @throws UnexpectedResponseException
     * @throws \LogicException             the upload has started
     */
    public function resume(string $mediaId): void
    {
        if (null !== $this->mediaId) {
            throw new \LogicException('The upload has started.');
        }
        $held = $this->apiClient->media->listMediaIngestParts($this->teamId, $mediaId);
        $size = $this->request->sizeBytes;
        $chunkSize = $held->maxChunkSizeBytes;
        $chunkCount = $held->chunkCount;
        if ($chunkSize < 1) {
            throw new UnexpectedResponseException('The API returned a chunk size below one byte.', 200);
        }
        if ($chunkCount !== intdiv($size - 1, $chunkSize) + 1) {
            throw self::sizeMismatch();
        }

        $heldParts = [];
        foreach ($held->parts as $part) {
            $heldParts[$part->partNumber] = $part;
        }
        $lastSize = $size - ($chunkCount - 1) * $chunkSize;
        $parts = [];
        // Counts the parts from the first up to the first that the storage lacks: the upload sends the file on from one
        // offset.
        for ($partNumber = 1; isset($heldParts[$partNumber]); ++$partNumber) {
            if ($heldParts[$partNumber]->sizeBytes !== ($partNumber < $chunkCount ? $chunkSize : $lastSize)) {
                throw self::sizeMismatch();
            }
            $parts[] = new CompletedPart($partNumber, $heldParts[$partNumber]->eTag);
        }

        // Requests the URLs before it keeps any state: a call that throws leaves the upload ready for another call.
        $partUrls = \count($parts) === $chunkCount ? [] : $this->requestPartUrls($mediaId, \count($parts) + 1, $chunkCount);

        $this->mediaId = $mediaId;
        $this->chunkSize = $chunkSize;
        $this->chunkCount = $chunkCount;
        $this->parts = $parts;
        $this->progress = min($size, \count($parts) * $chunkSize);
        $this->bytesToSkip = $this->seeks ? 0 : $this->progress;
        $this->keepPartUrls($partUrls);
    }

    /**
     * Sends the next chunk of the file. After the last chunk, it completes the ingest.
     *
     * When a call throws a `TransportException`, call it again: it sends the same chunk again. The last chunk reaches
     * the storage once: a call after it only completes the ingest and reads the status.
     *
     * The default client allows each attempt to send the chunk one hour. With the default RetryPolicy, a call can
     * therefore last about four hours before it throws.
     *
     * @return MediaIngestStatus|false false while the file has more chunks, then the status of the ingest
     *
     * @throws ApiException                `errorCode` is `PAYMENT_REQUIRED` when the user's storage has no room for the file;
     *                                     `isNotResumable()` when a part URL expired and the storage no longer holds the upload
     * @throws ValidationException         a file that does not seek has another size than the request; `errors` names
     *                                     `sizeBytes`
     * @throws TokenRequestException
     * @throws TransportException          the chunk did not reach the storage, or the completion of the ingest or the
     *                                     read of its status failed, after the retries
     * @throws UnexpectedResponseException
     * @throws \LogicException             a call follows the one that returned the status
     */
    public function nextChunk(): MediaIngestStatus|false
    {
        $mediaId = $this->getMediaId();
        if ($this->isComplete) {
            throw new \LogicException('The upload is complete.');
        }
        // Sends no chunk when the storage holds them all: this call follows `resume()`, a failed completion or a failed
        // read of the status, and elevate.io accepts a second completion.
        if (\count($this->parts) < $this->chunkCount) {
            $partNumber = \count($this->parts) + 1;
            $offset = ($partNumber - 1) * $this->chunkSize;
            $length = min($this->chunkSize, $this->request->sizeBytes - $offset);
            $this->parts[] = new CompletedPart($partNumber, $this->send($mediaId, $partNumber, $this->chunk($offset, $length, $partNumber === $this->chunkCount)));
            $this->progress = $offset + $length;
            $this->buffer = null;
            $this->bufferedBytes = 0;
            if ($partNumber < $this->chunkCount) {
                return false;
            }
        }

        $this->apiClient->media->completeMediaIngest($this->teamId, $mediaId, new CompleteMediaIngestRequest($this->parts));
        $status = $this->apiClient->media->getMediaIngestStatus($this->teamId, $mediaId);
        $this->isComplete = true;

        return $status;
    }

    /**
     * Sends every chunk that the file has left, then completes the ingest. It calls `nextChunk()` until that returns
     * the status, and throws what it throws: after a `TransportException`, call `upload()` again to continue.
     *
     * @param (\Closure(int): void)|null $onProgress receives `getProgress()` after each chunk
     *
     * @throws ApiException
     * @throws ValidationException
     * @throws TokenRequestException
     * @throws TransportException
     * @throws UnexpectedResponseException
     * @throws \LogicException
     */
    public function upload(?\Closure $onProgress = null): MediaIngestStatus
    {
        do {
            $status = $this->nextChunk();
            if (null !== $onProgress) {
                $onProgress($this->progress);
            }
        } while (false === $status);

        return $status;
    }

    private static function sizeMismatch(): ValidationException
    {
        return new ValidationException([['code' => 'SIZE_MISMATCH', 'path' => 'sizeBytes']]);
    }

    private function chunk(int $offset, int $length, bool $isLast): FileRange
    {
        if ($this->seeks) {
            return new FileRange($this->file, $offset, $length);
        }
        // Reads past the chunks that the storage holds: a resumed upload starts at the first byte of the file.
        while ($this->bytesToSkip > 0) {
            $skipped = \strlen((string) fread($this->file, min($this->bytesToSkip, 1_048_576)));
            if (0 === $skipped) {
                throw self::sizeMismatch();
            }
            $this->bytesToSkip -= $skipped;
        }
        // Copies the chunk out of a file that does not seek: a call after a failure sends the same bytes again.
        $this->buffer ??= fopen('php://temp', 'w+') ?: throw new \RuntimeException('PHP opened no temporary stream.');
        fseek($this->buffer, 0, \SEEK_END);
        // Asks for one byte past the last chunk: a file that gives it is longer than the request says.
        $wanted = $length + ($isLast ? 1 : 0);
        $this->bufferedBytes += (int) stream_copy_to_stream($this->file, $this->buffer, $wanted - $this->bufferedBytes);
        if ($this->bufferedBytes !== $length) {
            throw self::sizeMismatch();
        }

        return new FileRange($this->buffer, 0, $length);
    }

    /**
     * @return list<PartUrl>
     */
    private function requestPartUrls(string $mediaId, int $from, int $to): array
    {
        return $this->apiClient->media->createMediaIngestPartUrls($this->teamId, $mediaId, new CreateMediaIngestPartUrlsRequest($from, $to))->partUrls;
    }

    /**
     * @param list<PartUrl> $partUrls
     */
    private function keepPartUrls(array $partUrls): void
    {
        foreach ($partUrls as $partUrl) {
            $this->partUrls[$partUrl->partNumber] = $partUrl;
        }
    }

    private function start(): string
    {
        $ingest = $this->apiClient->media->initMediaIngest($this->teamId, $this->request);
        if ($ingest->maxChunkSizeBytes < 1) {
            throw new UnexpectedResponseException('The API returned a chunk size below one byte.', 201);
        }
        if ($ingest->chunkCount !== intdiv($this->request->sizeBytes - 1, $ingest->maxChunkSizeBytes) + 1) {
            throw new UnexpectedResponseException('The API returned a number of chunks that does not fit the size of the file.', 201);
        }
        $this->chunkSize = $ingest->maxChunkSizeBytes;
        $this->chunkCount = $ingest->chunkCount;
        $this->keepPartUrls($ingest->partUrls);

        return $this->mediaId = $ingest->mediaId;
    }

    /**
     * @return string the ETag that the storage gives the part
     */
    private function send(string $mediaId, int $partNumber, FileRange $chunk): string
    {
        $response = $this->put($partNumber, $chunk);
        // Requests fresh URLs once: the storage answers 403 to a part URL that has expired.
        if (403 === $response->statusCode) {
            $this->keepPartUrls($this->requestPartUrls($mediaId, $partNumber, $this->chunkCount));
            $response = $this->put($partNumber, $chunk);
        }

        $statusCode = $response->statusCode;
        if ($statusCode >= 500) {
            throw new TransportException(\sprintf('The storage failed with status %d at part %d.', $statusCode, $partNumber), $statusCode);
        }
        if ($statusCode < 200 || $statusCode >= 300) {
            throw new UnexpectedResponseException(\sprintf('The storage refused part %d with status %d.', $partNumber, $statusCode), $statusCode);
        }
        $eTag = $response->header('ETag');
        if (null === $eTag || '' === $eTag) {
            throw new UnexpectedResponseException(\sprintf('The storage returned no ETag for part %d.', $partNumber), $statusCode);
        }

        return $eTag;
    }

    private function put(int $partNumber, FileRange $chunk): Response
    {
        $partUrl = $this->partUrls[$partNumber] ?? throw new UnexpectedResponseException(\sprintf('The API returned no URL for part %d.', $partNumber));
        $headers = array_map(static fn (array $values): string => implode(', ', $values), $partUrl->headers);
        $request = new Request($partUrl->method, $partUrl->url, $headers, file: $chunk);
        try {
            // Sends the part as an idempotent request: the storage replaces a part that it already holds.
            return Retrier::send($this->apiClient->retryPolicy(), true, fn (): Response => $this->httpClient->send($request));
        } catch (HttpClientException $exception) {
            // Leaves the cause out of the chain: its trace holds the request, which carries the signed URL.
            throw new TransportException(\sprintf('The upload of part %d failed in transit: %s (%s).', $partNumber, $exception->getMessage(), $exception::class));
        }
    }
}
