<?php

declare(strict_types=1);

namespace Elevate\Tests\Api;

use Elevate\Api\ApiClient;
use Elevate\Api\MediaFileUpload;
use Elevate\Api\Model\IngestStatus;
use Elevate\Api\Model\InitMediaIngestRequest;
use Elevate\Auth\Tokens;
use Elevate\Config;
use Elevate\Exception\ApiException;
use Elevate\Exception\TransportException;
use Elevate\Exception\UnexpectedResponseException;
use Elevate\Exception\ValidationException;
use Elevate\Http\HttpClientException;
use Elevate\Http\Request;
use Elevate\RetryPolicy;
use Elevate\Tests\FixedClock;
use Elevate\Tests\Keys;
use Elevate\Tests\RecordingHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaFileUploadTest extends TestCase
{
    private const string TEAM_ID = '851c9c60-ac5e-440e-8e77-bdb75071f6b4';
    private const string MEDIA_ID = '9c4a7e52-1b7d-4f0e-a3f6-2d8b5e6c7a10';
    private const string MEDIA_URL = 'https://api.example.test/v1/teams/'.self::TEAM_ID.'/media/'.self::MEDIA_ID;
    private const int NOW = 1_800_000_000;

    private RecordingHttpClient $apiHttpClient;
    private RecordingHttpClient $storageHttpClient;
    /** @var resource */
    private $file;
    private MediaFileUpload $upload;

    protected function setUp(): void
    {
        $this->apiHttpClient = new RecordingHttpClient();
        $this->storageHttpClient = new RecordingHttpClient();
        // A file of ten bytes, which elevate.io splits into parts of four bytes.
        $this->file = self::file('aaaabbbbcc');
        $this->upload = new MediaFileUpload($this->apiClient(), self::TEAM_ID, new InitMediaIngestRequest('clip.mp4', 10), $this->file, $this->storageHttpClient);
    }

    public function testStartsTheIngestOnce(): void
    {
        $this->willStart();

        self::assertSame(self::MEDIA_ID, $this->upload->getMediaId());
        self::assertSame(0, $this->upload->getProgress());
        self::assertCount(1, $this->apiHttpClient->requests);
        $request = $this->apiHttpClient->requests[0];
        self::assertSame('POST', $request->method);
        self::assertSame('https://api.example.test/v1/teams/'.self::TEAM_ID.'/media/ingest-init', $request->url);
        self::assertSame(['filename' => 'clip.mp4', 'sizeBytes' => 10], json_decode($request->body, true));
        self::assertSame([], $this->storageHttpClient->requests);
    }

    public function testSendsEachChunkToItsPartUrlThenCompletesTheIngest(): void
    {
        $this->willStart();
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"one"']);
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"two"']);
        $this->storageHttpClient->willReturn(200, '', ['etag' => '"three"']);
        $this->apiHttpClient->willReturn(204, '');
        $this->apiHttpClient->willReturnJson(200, ['mediaId' => self::MEDIA_ID, 'status' => 'INGESTING', 'progressPercentage' => 0.5]);

        self::assertFalse($this->upload->nextChunk());
        self::assertSame(4, $this->upload->getProgress());
        self::assertFalse($this->upload->nextChunk());
        self::assertSame(8, $this->upload->getProgress());
        $status = $this->upload->nextChunk();

        self::assertNotFalse($status);
        self::assertSame(IngestStatus::Ingesting->value, $status->status);
        self::assertSame(0.5, $status->progressPercentage);
        self::assertSame(10, $this->upload->getProgress());

        self::assertCount(3, $this->storageHttpClient->requests);
        foreach (['aaaa', 'bbbb', 'cc'] as $index => $chunk) {
            $request = $this->storageHttpClient->requests[$index];
            self::assertSame('PUT', $request->method);
            self::assertSame('https://storage.example.test/part/'.($index + 1).'?signature=s', $request->url);
            self::assertSame(['Content-Length' => (string) \strlen($chunk), 'x-amz-checksum' => 'a, b'], $request->headers);
            self::assertSame($chunk, $request->body);
        }

        self::assertCount(3, $this->apiHttpClient->requests);
        [, $complete, $read] = $this->apiHttpClient->requests;
        self::assertSame('POST', $complete->method);
        self::assertSame(self::MEDIA_URL.'/ingest-complete', $complete->url);
        self::assertSame(['parts' => [
            ['partNumber' => 1, 'eTag' => '"one"'],
            ['partNumber' => 2, 'eTag' => '"two"'],
            ['partNumber' => 3, 'eTag' => '"three"'],
        ]], json_decode($complete->body, true));
        self::assertSame('GET', $read->method);
        self::assertSame(self::MEDIA_URL.'/ingest-status', $read->url);
    }

    public function testUploadsEveryChunkInOneCallAndReportsTheProgress(): void
    {
        $this->willStart();
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"one"']);
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"two"']);
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"three"']);
        $this->apiHttpClient->willReturn(204, '');
        $this->apiHttpClient->willReturnJson(200, ['mediaId' => self::MEDIA_ID, 'status' => 'INGESTING']);
        $progress = [];

        $status = $this->upload->upload(static function (int $sentBytes) use (&$progress): void {
            $progress[] = $sentBytes;
        });

        self::assertSame(IngestStatus::Ingesting->value, $status->status);
        self::assertSame([4, 8, 10], $progress);
        self::assertSame(['aaaa', 'bbbb', 'cc'], array_column($this->storageHttpClient->requests, 'body'));
    }

    public function testContinuesAnUploadInOneCallAfterAFailureInTransit(): void
    {
        $this->willStart();
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"one"']);
        $this->storageHttpClient->willThrow(new HttpClientException('Connection reset'));
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"two"']);
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"three"']);
        $this->apiHttpClient->willReturn(204, '');
        $this->apiHttpClient->willReturnJson(200, ['mediaId' => self::MEDIA_ID, 'status' => 'INGESTING']);

        try {
            $this->upload->upload();
            self::fail('The upload took the chunk.');
        } catch (TransportException) {
            self::assertSame(4, $this->upload->getProgress());
        }
        $this->upload->upload();

        self::assertSame(['aaaa', 'bbbb', 'bbbb', 'cc'], array_column($this->storageHttpClient->requests, 'body'));
    }

    public function testReportsThatTheStorageHasNoRoom(): void
    {
        $this->apiHttpClient->willReturnJson(402, ['code' => 'PAYMENT_REQUIRED', 'actionUrl' => 'https://elevate.example.test/storage']);

        try {
            $this->upload->nextChunk();
            self::fail('The upload started.');
        } catch (ApiException $exception) {
            self::assertSame('PAYMENT_REQUIRED', $exception->errorCode);
            self::assertSame('https://elevate.example.test/storage', $exception->actionUrl);
            self::assertSame([], $this->storageHttpClient->requests);
        }
    }

    public function testSendsTheSameChunkAgainAfterAFailureInTransit(): void
    {
        $this->willStart();
        $this->storageHttpClient->willThrow(new HttpClientException('Connection reset'));
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"one"']);

        try {
            $this->upload->nextChunk();
            self::fail('The upload took the chunk.');
        } catch (TransportException $exception) {
            self::assertNull($exception->statusCode);
            self::assertNull($exception->getPrevious());
            self::assertStringNotContainsString('signature', $exception->getMessage());
            self::assertSame(0, $this->upload->getProgress());
        }

        self::assertFalse($this->upload->nextChunk());
        self::assertSame(4, $this->upload->getProgress());
        self::assertSame($this->storageHttpClient->requests[0]->url, $this->storageHttpClient->requests[1]->url);
        self::assertSame('aaaa', $this->storageHttpClient->requests[1]->body);
    }

    public function testReadsEachChunkFromItsOffsetWhateverThePositionOfTheFile(): void
    {
        $this->willStart();
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"one"']);
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"two"']);
        $this->upload->nextChunk();
        fseek($this->file, 9);

        $this->upload->nextChunk();

        self::assertSame('bbbb', $this->storageHttpClient->requests[1]->body);
    }

    public function testRefusesAFileOfAnotherSize(): void
    {
        try {
            new MediaFileUpload($this->apiClient(), self::TEAM_ID, new InitMediaIngestRequest('clip.mp4', 11), $this->file, $this->storageHttpClient);
            self::fail('The upload took the file.');
        } catch (ValidationException $exception) {
            self::assertSame([['code' => 'SIZE_MISMATCH', 'path' => 'sizeBytes']], $exception->errors);
            self::assertSame([], $this->apiHttpClient->requests);
        }
    }

    public function testRefusesAFileThatIsClosed(): void
    {
        fclose($this->file);

        $this->expectException(\InvalidArgumentException::class);

        new MediaFileUpload($this->apiClient(), self::TEAM_ID, new InitMediaIngestRequest('clip.mp4', 10), $this->file, $this->storageHttpClient);
    }

    public function testSendsTheChunksOfAFileThatDoesNotSeek(): void
    {
        $upload = $this->uploadOfAFileThatDoesNotSeek('aaaabbbbcc');
        $this->willStart();
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"one"']);
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"two"']);
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"three"']);
        $this->apiHttpClient->willReturn(204, '');
        $this->apiHttpClient->willReturnJson(200, ['mediaId' => self::MEDIA_ID, 'status' => 'INGESTING', 'progressPercentage' => 0.5]);

        self::assertFalse($upload->nextChunk());
        self::assertFalse($upload->nextChunk());
        self::assertNotFalse($upload->nextChunk());

        self::assertSame(10, $upload->getProgress());
        self::assertSame(['aaaa', 'bbbb', 'cc'], array_column($this->storageHttpClient->requests, 'body'));
    }

    public function testSendsTheSameChunkAgainFromAFileThatDoesNotSeek(): void
    {
        $upload = $this->uploadOfAFileThatDoesNotSeek('aaaabbbbcc');
        $this->willStart();
        $this->storageHttpClient->willThrow(new HttpClientException('Connection reset'));
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"one"']);
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"two"']);

        try {
            $upload->nextChunk();
            self::fail('The upload took the chunk.');
        } catch (TransportException) {
            self::assertSame(0, $upload->getProgress());
        }
        $upload->nextChunk();
        $upload->nextChunk();

        self::assertSame(['aaaa', 'aaaa', 'bbbb'], array_column($this->storageHttpClient->requests, 'body'));
    }

    /**
     * @param int<0, max> $chunksSent
     */
    #[DataProvider('filesOfAnotherSizeThatDoNotSeek')]
    public function testReportsAFileThatDoesNotSeekAndHasAnotherSize(string $content, int $chunksSent): void
    {
        $upload = $this->uploadOfAFileThatDoesNotSeek($content);
        $this->willStart();
        for ($sent = 0; $sent < $chunksSent; ++$sent) {
            $this->storageHttpClient->willReturn(200, '', ['ETag' => '"tag"']);
            $upload->nextChunk();
        }

        // Asks twice: the second call reports the file again, and sends nothing.
        foreach ([1, 2] as $call) {
            try {
                $upload->nextChunk();
                self::fail('The upload took the chunk.');
            } catch (ValidationException $exception) {
                self::assertSame([['code' => 'SIZE_MISMATCH', 'path' => 'sizeBytes']], $exception->errors);
            }
        }
        self::assertCount($chunksSent, $this->storageHttpClient->requests);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function filesOfAnotherSizeThatDoNotSeek(): array
    {
        return [
            'ends inside a chunk' => ['aaaabb', 1],
            'ends inside the last chunk' => ['aaaabbbbc', 2],
            'has a byte after the last chunk' => ['aaaabbbbccd', 2],
        ];
    }

    public function testReportsAFailureOfTheStorage(): void
    {
        $this->willStart();
        $this->storageHttpClient->willReturn(503, '<Error><Code>SlowDown</Code></Error>');

        try {
            $this->upload->nextChunk();
            self::fail('The upload took the chunk.');
        } catch (TransportException $exception) {
            self::assertSame(503, $exception->statusCode);
            self::assertSame(0, $this->upload->getProgress());
        }
    }

    /**
     * @return iterable<string, array{int, array<string, string>}>
     */
    public static function unreadableStorageResponses(): iterable
    {
        yield 'a refusal' => [400, []];
        yield 'a redirect' => [307, ['Location' => 'https://elsewhere.example.test']];
        yield 'no ETag' => [200, []];
        yield 'an empty ETag' => [200, ['ETag' => '']];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('unreadableStorageResponses')]
    public function testReportsAStorageResponseThatItCannotRead(int $statusCode, array $headers): void
    {
        $this->willStart();
        $this->storageHttpClient->willReturn($statusCode, '', $headers);

        try {
            $this->upload->nextChunk();
            self::fail('The upload took the chunk.');
        } catch (UnexpectedResponseException $exception) {
            self::assertSame($statusCode, $exception->statusCode);
            self::assertSame(0, $this->upload->getProgress());
        }
    }

    public function testCompletesTheIngestAgainWithoutSendingTheLastChunkAgain(): void
    {
        $this->willStart();
        foreach (['"one"', '"two"', '"three"'] as $eTag) {
            $this->storageHttpClient->willReturn(200, '', ['ETag' => $eTag]);
        }
        $this->apiHttpClient->willReturn(503, '');
        $this->apiHttpClient->willReturn(204, '');
        $this->apiHttpClient->willReturnJson(200, ['mediaId' => self::MEDIA_ID, 'status' => 'AWAITING_UPLOAD']);
        $this->upload->nextChunk();
        $this->upload->nextChunk();

        try {
            $this->upload->nextChunk();
            self::fail('The upload completed the ingest.');
        } catch (TransportException $exception) {
            self::assertSame(503, $exception->statusCode);
            self::assertSame(10, $this->upload->getProgress());
        }
        $status = $this->upload->nextChunk();

        self::assertNotFalse($status);
        self::assertSame(IngestStatus::AwaitingUpload->value, $status->status);
        self::assertCount(3, $this->storageHttpClient->requests);
        self::assertCount(4, $this->apiHttpClient->requests);
        [, $failed, $complete, $read] = $this->apiHttpClient->requests;
        self::assertSame(self::MEDIA_URL.'/ingest-complete', $complete->url);
        self::assertSame($failed->body, $complete->body);
        self::assertCount(3, self::partsOf($complete->body));
        self::assertSame(self::MEDIA_URL.'/ingest-status', $read->url);
    }

    public function testReadsTheStatusAgainAfterAFailedRead(): void
    {
        $this->willStart();
        foreach (['"one"', '"two"', '"three"'] as $eTag) {
            $this->storageHttpClient->willReturn(200, '', ['ETag' => $eTag]);
        }
        $this->apiHttpClient->willReturn(204, '');
        $this->apiHttpClient->willReturn(503, '');
        $this->apiHttpClient->willReturn(204, '');
        $this->apiHttpClient->willReturnJson(200, ['mediaId' => self::MEDIA_ID, 'status' => 'INGESTING']);
        $this->upload->nextChunk();
        $this->upload->nextChunk();

        try {
            $this->upload->nextChunk();
            self::fail('The upload read the status.');
        } catch (TransportException $exception) {
            self::assertSame(503, $exception->statusCode);
        }
        $status = $this->upload->nextChunk();

        self::assertNotFalse($status);
        self::assertSame(IngestStatus::Ingesting->value, $status->status);
        self::assertCount(3, $this->storageHttpClient->requests);
        self::assertCount(5, $this->apiHttpClient->requests);
        self::assertSame(self::MEDIA_URL.'/ingest-complete', $this->apiHttpClient->requests[3]->url);
        self::assertSame(self::MEDIA_URL.'/ingest-status', $this->apiHttpClient->requests[4]->url);
    }

    public function testSendsTheLastChunkAgainAfterAFailureInTransit(): void
    {
        $this->willStart();
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"one"']);
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"two"']);
        $this->storageHttpClient->willThrow(new HttpClientException('Connection reset'));
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"three"']);
        $this->apiHttpClient->willReturn(204, '');
        $this->apiHttpClient->willReturnJson(200, ['mediaId' => self::MEDIA_ID, 'status' => 'INGESTING']);
        $this->upload->nextChunk();
        $this->upload->nextChunk();

        try {
            $this->upload->nextChunk();
            self::fail('The upload took the chunk.');
        } catch (TransportException) {
            self::assertSame(8, $this->upload->getProgress());
            self::assertCount(1, $this->apiHttpClient->requests);
        }

        self::assertNotFalse($this->upload->nextChunk());
        self::assertSame(10, $this->upload->getProgress());
        self::assertCount(4, $this->storageHttpClient->requests);
        self::assertSame($this->storageHttpClient->requests[2]->url, $this->storageHttpClient->requests[3]->url);
        self::assertCount(3, self::partsOf($this->apiHttpClient->requests[1]->body));
    }

    public function testReportsAChunkSizeBelowOneByte(): void
    {
        $this->apiHttpClient->willReturnJson(201, ['mediaId' => self::MEDIA_ID, 'maxChunkSizeBytes' => 0, 'chunkCount' => 1, 'partUrls' => []]);

        try {
            $this->upload->getMediaId();
            self::fail('The upload started.');
        } catch (UnexpectedResponseException $exception) {
            self::assertSame(201, $exception->statusCode);
            self::assertSame('The API returned a chunk size below one byte.', $exception->getMessage());
        }
    }

    public function testReportsANumberOfChunksThatDoesNotFitTheFile(): void
    {
        $this->apiHttpClient->willReturnJson(201, ['mediaId' => self::MEDIA_ID, 'maxChunkSizeBytes' => 4, 'chunkCount' => 4, 'partUrls' => []]);

        try {
            $this->upload->getMediaId();
            self::fail('The upload started.');
        } catch (UnexpectedResponseException $exception) {
            self::assertSame(201, $exception->statusCode);
            self::assertSame('The API returned a number of chunks that does not fit the size of the file.', $exception->getMessage());
        }
    }

    public function testReportsAPartWithoutAUrl(): void
    {
        $this->apiHttpClient->willReturnJson(201, [
            'mediaId' => self::MEDIA_ID,
            'maxChunkSizeBytes' => 4,
            'chunkCount' => 3,
            'partUrls' => [['partNumber' => 1, 'url' => 'https://storage.example.test/part/1?signature=s', 'method' => 'PUT', 'headers' => []]],
        ]);
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"one"']);
        self::assertFalse($this->upload->nextChunk());

        try {
            $this->upload->nextChunk();
            self::fail('The upload took the chunk.');
        } catch (UnexpectedResponseException $exception) {
            self::assertSame('The API returned no URL for part 2.', $exception->getMessage());
            self::assertCount(1, $this->storageHttpClient->requests);
            self::assertSame(4, $this->upload->getProgress());
        }
    }

    public function testRefusesAChunkAfterTheLast(): void
    {
        $this->willStart(sizeBytes: 4);
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"one"']);
        $this->apiHttpClient->willReturn(204, '');
        $this->apiHttpClient->willReturnJson(200, ['mediaId' => self::MEDIA_ID, 'status' => 'AWAITING_UPLOAD']);
        $upload = new MediaFileUpload($this->apiClient(), self::TEAM_ID, new InitMediaIngestRequest('clip.mp4', 4), self::file('aaaa'), $this->storageHttpClient);
        $upload->nextChunk();

        $this->expectException(\LogicException::class);

        $upload->nextChunk();
    }

    public function testRequestsFreshUrlsWhenAPartUrlHasExpired(): void
    {
        $this->willStart();
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"one"']);
        $this->storageHttpClient->willReturn(403, '<Error><Code>AccessDenied</Code></Error>');
        $this->willReturnPartUrls(2, 3);
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"two"']);
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"three"']);
        $this->apiHttpClient->willReturn(204, '');
        $this->apiHttpClient->willReturnJson(200, ['mediaId' => self::MEDIA_ID, 'status' => 'INGESTING']);

        $this->upload->nextChunk();
        self::assertFalse($this->upload->nextChunk());
        self::assertNotFalse($this->upload->nextChunk());

        self::assertSame(['chunkFrom' => 2, 'chunkTo' => 3], json_decode($this->apiHttpClient->requests[1]->body, true));
        self::assertSame([
            'https://storage.example.test/part/1?signature=s',
            'https://storage.example.test/part/2?signature=s',
            'https://storage.example.test/fresh/2?signature=s',
            'https://storage.example.test/fresh/3?signature=s',
        ], array_map(static fn (Request $request): string => $request->url, $this->storageHttpClient->requests));
        self::assertSame('bbbb', $this->storageHttpClient->requests[2]->body);
    }

    public function testReportsAStorageThatRefusesAFreshUrl(): void
    {
        $this->willStart();
        $this->storageHttpClient->willReturn(403, '');
        $this->willReturnPartUrls(1, 3);
        $this->storageHttpClient->willReturn(403, '');

        try {
            $this->upload->nextChunk();
            self::fail('The upload took the chunk.');
        } catch (UnexpectedResponseException $exception) {
            self::assertSame(403, $exception->statusCode);
            self::assertCount(2, $this->storageHttpClient->requests);
            self::assertSame(0, $this->upload->getProgress());
        }
    }

    public function testReportsAnExpiredPartUrlOfAnUploadThatCannotResume(): void
    {
        $this->willStart();
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"one"']);
        $this->storageHttpClient->willReturn(403, '');
        $this->apiHttpClient->willReturnJson(409, ['code' => 'INGEST_NOT_RESUMABLE']);
        $this->upload->nextChunk();

        try {
            $this->upload->nextChunk();
            self::fail('The upload took the chunk.');
        } catch (ApiException $exception) {
            self::assertTrue($exception->isNotResumable());
            self::assertSame(self::MEDIA_URL.'/ingest-part-urls', $this->apiHttpClient->requests[1]->url);
            self::assertCount(2, $this->storageHttpClient->requests);
            self::assertSame(4, $this->upload->getProgress());
        }
    }

    public function testResumesAfterThePartsThatTheStorageHolds(): void
    {
        $this->willListParts([1 => '"one"']);
        $this->willReturnPartUrls(2, 3);
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"two"']);
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"three"']);
        $this->apiHttpClient->willReturn(204, '');
        $this->apiHttpClient->willReturnJson(200, ['mediaId' => self::MEDIA_ID, 'status' => 'INGESTING']);

        $this->upload->resume(self::MEDIA_ID);
        self::assertSame(self::MEDIA_ID, $this->upload->getMediaId());
        self::assertSame(4, $this->upload->getProgress());
        self::assertFalse($this->upload->nextChunk());
        self::assertNotFalse($this->upload->nextChunk());
        self::assertSame(['bbbb', 'cc'], array_map(static fn (Request $request): string => $request->body, $this->storageHttpClient->requests));

        [$list, $urls, $complete] = $this->apiHttpClient->requests;
        self::assertSame('GET', $list->method);
        self::assertSame(self::MEDIA_URL.'/ingest-parts', $list->url);
        self::assertSame('POST', $urls->method);
        self::assertSame(self::MEDIA_URL.'/ingest-part-urls', $urls->url);
        self::assertSame(['chunkFrom' => 2, 'chunkTo' => 3], json_decode($urls->body, true));
        self::assertSame(
            ['https://storage.example.test/fresh/2?signature=s', 'https://storage.example.test/fresh/3?signature=s'],
            array_map(static fn (Request $request): string => $request->url, $this->storageHttpClient->requests),
        );
        self::assertSame(['parts' => [
            ['partNumber' => 1, 'eTag' => '"one"'],
            ['partNumber' => 2, 'eTag' => '"two"'],
            ['partNumber' => 3, 'eTag' => '"three"'],
        ]], json_decode($complete->body, true));
    }

    public function testResumesAFileThatDoesNotSeekAfterThePartsThatTheStorageHolds(): void
    {
        $upload = $this->uploadOfAFileThatDoesNotSeek('aaaabbbbcc');
        $this->willListParts([1 => '"one"']);
        $this->willReturnPartUrls(2, 3);
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"two"']);
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"three"']);
        $this->apiHttpClient->willReturn(204, '');
        $this->apiHttpClient->willReturnJson(200, ['mediaId' => self::MEDIA_ID, 'status' => 'INGESTING']);

        $upload->resume(self::MEDIA_ID);
        self::assertFalse($upload->nextChunk());
        self::assertNotFalse($upload->nextChunk());

        self::assertSame(['bbbb', 'cc'], array_column($this->storageHttpClient->requests, 'body'));
    }

    public function testResumesFromTheFirstPartThatTheStorageLacks(): void
    {
        $this->willListParts([1 => '"one"', 3 => '"three"']);
        $this->willReturnPartUrls(2, 3);

        $this->upload->resume(self::MEDIA_ID);

        self::assertSame(4, $this->upload->getProgress());
        self::assertSame(['chunkFrom' => 2, 'chunkTo' => 3], json_decode($this->apiHttpClient->requests[1]->body, true));
    }

    public function testResumesFromTheStartWhenTheStorageHoldsNoPart(): void
    {
        $this->willListParts([]);
        $this->willReturnPartUrls(1, 3);

        $this->upload->resume(self::MEDIA_ID);

        self::assertSame(0, $this->upload->getProgress());
    }

    public function testCompletesTheIngestWhenTheStorageHoldsEveryPart(): void
    {
        $this->willListParts([1 => '"one"', 2 => '"two"', 3 => '"three"']);
        $this->apiHttpClient->willReturn(204, '');
        $this->apiHttpClient->willReturnJson(200, ['mediaId' => self::MEDIA_ID, 'status' => 'INGESTING']);

        $this->upload->resume(self::MEDIA_ID);
        self::assertSame(10, $this->upload->getProgress());
        self::assertCount(1, $this->apiHttpClient->requests);
        $status = $this->upload->nextChunk();

        self::assertNotFalse($status);
        self::assertSame(IngestStatus::Ingesting->value, $status->status);
        self::assertSame(self::MEDIA_URL.'/ingest-complete', $this->apiHttpClient->requests[1]->url);
        self::assertSame([], $this->storageHttpClient->requests);
    }

    public function testRefusesToResumeWithAFileOfAnotherSize(): void
    {
        $this->willListParts([1 => '"one"'], chunkCount: 4);

        try {
            $this->upload->resume(self::MEDIA_ID);
            self::fail('The upload resumed.');
        } catch (ValidationException $exception) {
            self::assertSame([['code' => 'SIZE_MISMATCH', 'path' => 'sizeBytes']], $exception->errors);
            self::assertCount(1, $this->apiHttpClient->requests);
        }
    }

    /**
     * @return iterable<string, array{array<int, string>, array<int, int>}>
     */
    public static function partsOfAnotherSize(): iterable
    {
        yield 'a part before the offset' => [[1 => '"one"'], [1 => 3]];
        yield 'the last part' => [[1 => '"one"', 2 => '"two"', 3 => '"three"'], [3 => 3]];
    }

    /**
     * @param array<int, string> $eTags
     * @param array<int, int>    $sizes
     */
    #[DataProvider('partsOfAnotherSize')]
    public function testRefusesToResumeWhenAPartHasAnotherSize(array $eTags, array $sizes): void
    {
        $this->willListParts($eTags, sizes: $sizes);

        try {
            $this->upload->resume(self::MEDIA_ID);
            self::fail('The upload resumed.');
        } catch (ValidationException $exception) {
            self::assertSame([['code' => 'SIZE_MISMATCH', 'path' => 'sizeBytes']], $exception->errors);
            self::assertCount(1, $this->apiHttpClient->requests);
        }
    }

    public function testResumesOverAPartOfAnotherSizeThatItSendsAgain(): void
    {
        $this->willListParts([1 => '"one"', 3 => '"three"', 4 => '"four"', 5 => '"five"'], chunkCount: 5, sizes: [3 => 1]);
        $this->willReturnPartUrls(2, 5);
        $upload = new MediaFileUpload($this->apiClient(), self::TEAM_ID, new InitMediaIngestRequest('clip.mp4', 18), self::file(str_repeat('a', 18)), $this->storageHttpClient);

        $upload->resume(self::MEDIA_ID);

        self::assertSame(4, $upload->getProgress());
    }

    public function testResumesAgainAfterAFailedRequestForPartUrls(): void
    {
        $this->willListParts([1 => '"one"']);
        $this->apiHttpClient->willReturn(503, '');
        $this->willListParts([1 => '"one"']);
        $this->willReturnPartUrls(2, 3);
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"two"']);

        try {
            $this->upload->resume(self::MEDIA_ID);
            self::fail('The upload resumed.');
        } catch (TransportException $exception) {
            self::assertSame(503, $exception->statusCode);
            self::assertSame(0, $this->upload->getProgress());
        }

        $this->upload->resume(self::MEDIA_ID);
        self::assertSame(4, $this->upload->getProgress());
        self::assertFalse($this->upload->nextChunk());
        self::assertSame('https://storage.example.test/fresh/2?signature=s', $this->storageHttpClient->requests[0]->url);
    }

    public function testCompletesAgainAfterAFailedCompletionOfAResumedUpload(): void
    {
        $this->willListParts([1 => '"one"', 2 => '"two"', 3 => '"three"']);
        $this->apiHttpClient->willReturn(204, '');
        $this->apiHttpClient->willReturn(503, '');
        $this->apiHttpClient->willReturn(204, '');
        $this->apiHttpClient->willReturnJson(200, ['mediaId' => self::MEDIA_ID, 'status' => 'INGESTING']);
        $this->upload->resume(self::MEDIA_ID);

        try {
            $this->upload->nextChunk();
            self::fail('The upload read the status.');
        } catch (TransportException $exception) {
            self::assertSame(503, $exception->statusCode);
        }

        self::assertNotFalse($this->upload->nextChunk());
        self::assertCount(5, $this->apiHttpClient->requests);
        self::assertSame(self::MEDIA_URL.'/ingest-complete', $this->apiHttpClient->requests[3]->url);
        self::assertCount(3, self::partsOf($this->apiHttpClient->requests[3]->body));
        self::assertSame([], $this->storageHttpClient->requests);
    }

    public function testReportsAnUploadThatCannotResume(): void
    {
        $this->apiHttpClient->willReturnJson(409, ['code' => 'INGEST_NOT_RESUMABLE']);

        try {
            $this->upload->resume(self::MEDIA_ID);
            self::fail('The upload resumed.');
        } catch (ApiException $exception) {
            self::assertTrue($exception->isNotResumable());
        }
    }

    public function testReportsAChunkSizeBelowOneByteWhenItResumes(): void
    {
        $this->apiHttpClient->willReturnJson(200, ['maxChunkSizeBytes' => 0, 'chunkCount' => 3, 'parts' => []]);

        try {
            $this->upload->resume(self::MEDIA_ID);
            self::fail('The upload resumed.');
        } catch (UnexpectedResponseException $exception) {
            self::assertSame(200, $exception->statusCode);
            self::assertSame('The API returned a chunk size below one byte.', $exception->getMessage());
            self::assertCount(1, $this->apiHttpClient->requests);
        }
    }

    public function testRefusesToResumeAnUploadThatHasStarted(): void
    {
        $this->willStart();
        $this->upload->getMediaId();

        $this->expectException(\LogicException::class);

        $this->upload->resume(self::MEDIA_ID);
    }

    public function testSendsAPartAndTheCompletionAgainAfterAFailure(): void
    {
        $upload = new MediaFileUpload($this->apiClient(new RetryPolicy(2, 0.0)), self::TEAM_ID, new InitMediaIngestRequest('clip.mp4', 4), self::file('aaaa'), $this->storageHttpClient);
        $this->willStart(sizeBytes: 4);
        $this->storageHttpClient->willThrow(new HttpClientException('Connection reset'));
        $this->storageHttpClient->willReturn(503, '<Error><Code>SlowDown</Code></Error>');
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"one"']);
        $this->apiHttpClient->willReturn(503, '');
        $this->apiHttpClient->willReturn(204, '');
        $this->apiHttpClient->willReturnJson(200, ['mediaId' => self::MEDIA_ID, 'status' => 'INGESTING']);

        self::assertNotFalse($upload->nextChunk());

        self::assertCount(3, $this->storageHttpClient->requests);
        self::assertSame(
            ['/ingest-init', '/ingest-complete', '/ingest-complete', '/ingest-status'],
            array_map(static fn (Request $request): string => (string) strrchr($request->url, '/'), $this->apiHttpClient->requests),
        );
    }

    public function testStartsTheIngestOnceAfterAFailure(): void
    {
        $upload = new MediaFileUpload($this->apiClient(new RetryPolicy(2, 0.0)), self::TEAM_ID, new InitMediaIngestRequest('clip.mp4', 4), self::file('aaaa'), $this->storageHttpClient);
        $this->apiHttpClient->willReturn(503, '');

        try {
            $upload->getMediaId();
            self::fail('The upload started.');
        } catch (TransportException $exception) {
            self::assertSame(503, $exception->statusCode);
            self::assertCount(1, $this->apiHttpClient->requests);
        }
    }

    public function testRequestsFreshUrlsAgainAfterAFailure(): void
    {
        $upload = new MediaFileUpload($this->apiClient(new RetryPolicy(2, 0.0)), self::TEAM_ID, new InitMediaIngestRequest('clip.mp4', 4), self::file('aaaa'), $this->storageHttpClient);
        $this->willStart(sizeBytes: 4);
        $this->storageHttpClient->willReturn(403, '');
        $this->apiHttpClient->willReturn(502, '');
        $this->willReturnPartUrls(1, 1);
        $this->storageHttpClient->willReturn(200, '', ['ETag' => '"one"']);
        $this->apiHttpClient->willReturn(204, '');
        $this->apiHttpClient->willReturnJson(200, ['mediaId' => self::MEDIA_ID, 'status' => 'INGESTING']);

        self::assertNotFalse($upload->nextChunk());
        self::assertCount(2, $this->storageHttpClient->requests);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function partsOf(string $completeBody): array
    {
        $body = json_decode($completeBody, true);
        self::assertIsArray($body);
        self::assertIsArray($body['parts']);

        return $body['parts'];
    }

    /**
     * @return resource
     */
    private static function file(string $content)
    {
        $file = tmpfile();
        self::assertIsResource($file);
        fwrite($file, $content);

        return $file;
    }

    private function uploadOfAFileThatDoesNotSeek(string $content): MediaFileUpload
    {
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0);
        self::assertIsArray($pair);
        fwrite($pair[1], $content);
        fclose($pair[1]);

        return new MediaFileUpload($this->apiClient(), self::TEAM_ID, new InitMediaIngestRequest('clip.mp4', 10), $pair[0], $this->storageHttpClient);
    }

    private function apiClient(?RetryPolicy $retryPolicy = null): ApiClient
    {
        return new ApiClient(
            new Config('client-id', Keys::ecPrivateKey(), 'key-id', 'https://auth.example.test', 'https://api.example.test', $retryPolicy ?? new RetryPolicy(retries: 0)),
            new Tokens('the-access-token', 'the-refresh-token', new \DateTimeImmutable('@'.(self::NOW + 3600)), ['media:write']),
            static function (): void {},
            $this->apiHttpClient,
            FixedClock::at(self::NOW),
        );
    }

    private function willStart(int $sizeBytes = 10): void
    {
        $partUrls = [];
        for ($partNumber = 1, $left = $sizeBytes; $left > 0; ++$partNumber, $left -= 4) {
            $partUrls[] = [
                'partNumber' => $partNumber,
                'url' => 'https://storage.example.test/part/'.$partNumber.'?signature=s',
                'method' => 'PUT',
                'headers' => ['Content-Length' => [(string) min(4, $left)], 'x-amz-checksum' => ['a', 'b']],
            ];
        }
        $this->apiHttpClient->willReturnJson(201, [
            'mediaId' => self::MEDIA_ID,
            'maxChunkSizeBytes' => 4,
            'chunkCount' => \count($partUrls),
            'partUrls' => $partUrls,
        ]);
    }

    /**
     * @param array<int, string> $eTags the ETag of each part that the storage holds, by part number
     * @param array<int, int>    $sizes the size of each part that does not have the size that the file gives it
     */
    private function willListParts(array $eTags, int $chunkCount = 3, array $sizes = []): void
    {
        $this->apiHttpClient->willReturnJson(200, [
            'maxChunkSizeBytes' => 4,
            'chunkCount' => $chunkCount,
            'parts' => array_map(
                static fn (int $partNumber, string $eTag): array => [
                    'partNumber' => $partNumber,
                    'eTag' => $eTag,
                    'sizeBytes' => $sizes[$partNumber] ?? ($partNumber === $chunkCount ? 2 : 4),
                ],
                array_keys($eTags),
                $eTags,
            ),
        ]);
    }

    private function willReturnPartUrls(int $from, int $to): void
    {
        $this->apiHttpClient->willReturnJson(200, ['partUrls' => array_map(
            static fn (int $partNumber): array => [
                'partNumber' => $partNumber,
                'url' => 'https://storage.example.test/fresh/'.$partNumber.'?signature=s',
                'method' => 'PUT',
                'headers' => [],
            ],
            range($from, $to),
        )]);
    }
}
