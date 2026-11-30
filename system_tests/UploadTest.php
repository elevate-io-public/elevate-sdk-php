<?php

declare(strict_types=1);

namespace Elevate\SystemTests;

use Elevate\Api\MediaFileUpload;
use Elevate\Api\Model\CreateProjectRequest;
use Elevate\Api\Model\IngestStatus;
use Elevate\Api\Model\InitMediaIngestRequest;
use Elevate\Exception\ApiException;
use Elevate\SystemTests\Support\FakeElevate;
use PHPUnit\Framework\Attributes\DataProvider;

final class UploadTest extends SystemTestCase
{
    private const string FILE = 'The quick brown fox jumps over the lazy dog.';
    private const int CHUNK_SIZE = 16;

    protected function setUp(): void
    {
        parent::setUp();
        $this->elevate->useChunkSize(self::CHUNK_SIZE);
    }

    public function testUploadsAFileChunkByChunkAndReadsTheIngestToItsEnd(): void
    {
        $apiClient = $this->apiClient($this->connect()->tokens);
        $project = $apiClient->projects->createProject(self::TEAM_ID, new CreateProjectRequest('Election night'))->project;
        $upload = new MediaFileUpload($apiClient, self::TEAM_ID, new InitMediaIngestRequest('fox.txt', \strlen(self::FILE), $project->id), self::file(self::FILE));

        $progress = [];
        do {
            $status = $upload->nextChunk();
            $progress[] = $upload->getProgress();
        } while (false === $status);

        $mediaId = $upload->getMediaId();
        self::assertNotFalse($status);
        self::assertSame($mediaId, $status->mediaId);
        self::assertSame(IngestStatus::Ingesting->value, $status->status);
        self::assertSame([16, 32, 44], $progress);
        self::assertSame([
            1 => ['eTag' => '"'.md5('The quick brown ').'"', 'sizeBytes' => 16],
            2 => ['eTag' => '"'.md5('fox jumps over t').'"', 'sizeBytes' => 16],
            3 => ['eTag' => '"'.md5('he lazy dog.').'"', 'sizeBytes' => 12],
        ], $this->elevate->parts($mediaId));
        self::assertSame(
            ['createProject', 'initMediaIngest', 'completeMediaIngest', 'getMediaIngestStatus'],
            $this->elevate->operations(),
        );

        $this->elevate->moveIngest($mediaId, IngestStatus::Completed->value);
        self::assertSame(IngestStatus::Completed->value, $apiClient->media->getMediaIngestStatus(self::TEAM_ID, $mediaId)->status);
    }

    public function testUploadsAFileOfOneChunk(): void
    {
        $apiClient = $this->apiClient($this->connect()->tokens);
        $upload = new MediaFileUpload($apiClient, self::TEAM_ID, new InitMediaIngestRequest('fox.txt', self::CHUNK_SIZE), self::file(substr(self::FILE, 0, self::CHUNK_SIZE)));

        $status = $upload->nextChunk();

        self::assertNotFalse($status);
        self::assertSame(self::CHUNK_SIZE, $upload->getProgress());
        self::assertCount(1, $this->elevate->parts($upload->getMediaId()));
    }

    public function testUploadsAFileThatDoesNotSeek(): void
    {
        $apiClient = $this->apiClient($this->connect()->tokens);
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0);
        self::assertIsArray($pair);
        fwrite($pair[1], self::FILE);
        fclose($pair[1]);
        $upload = new MediaFileUpload($apiClient, self::TEAM_ID, new InitMediaIngestRequest('fox.txt', \strlen(self::FILE)), $pair[0]);

        $upload->upload();

        self::assertSame([
            1 => ['eTag' => '"'.md5('The quick brown ').'"', 'sizeBytes' => 16],
            2 => ['eTag' => '"'.md5('fox jumps over t').'"', 'sizeBytes' => 16],
            3 => ['eTag' => '"'.md5('he lazy dog.').'"', 'sizeBytes' => 12],
        ], $this->elevate->parts($upload->getMediaId()));
    }

    public function testUploadsOnAfterThePartUrlsExpire(): void
    {
        $apiClient = $this->apiClient($this->connect()->tokens);
        $upload = new MediaFileUpload($apiClient, self::TEAM_ID, new InitMediaIngestRequest('fox.txt', \strlen(self::FILE)), self::file(self::FILE));
        $upload->nextChunk();
        $this->elevate->advance(FakeElevate::PART_URL_LIFETIME_SECONDS);

        self::assertFalse($upload->nextChunk());
        self::assertNotFalse($upload->nextChunk());

        self::assertSame(
            ['"'.md5('The quick brown ').'"', '"'.md5('fox jumps over t').'"', '"'.md5('he lazy dog.').'"'],
            array_column($this->elevate->parts($upload->getMediaId()), 'eTag'),
        );
        self::assertSame(1, array_count_values($this->elevate->operations())['createMediaIngestPartUrls']);
    }

    public function testResumesAnUploadInAnotherProcess(): void
    {
        $apiClient = $this->apiClient($this->connect()->tokens);
        $request = new InitMediaIngestRequest('fox.txt', \strlen(self::FILE));
        $interrupted = new MediaFileUpload($apiClient, self::TEAM_ID, $request, self::file(self::FILE));
        $interrupted->nextChunk();
        $mediaId = $interrupted->getMediaId();

        $upload = new MediaFileUpload($apiClient, self::TEAM_ID, $request, self::file(self::FILE));
        $upload->resume($mediaId);
        self::assertSame(self::CHUNK_SIZE, $upload->getProgress());
        do {
            $status = $upload->nextChunk();
        } while (false === $status);

        self::assertSame($mediaId, $status->mediaId);
        self::assertSame(IngestStatus::Ingesting->value, $status->status);
        self::assertSame(\strlen(self::FILE), $upload->getProgress());
        self::assertSame(
            ['"'.md5('The quick brown ').'"', '"'.md5('fox jumps over t').'"', '"'.md5('he lazy dog.').'"'],
            array_column($this->elevate->parts($mediaId), 'eTag'),
        );
        self::assertSame(
            ['initMediaIngest', 'listMediaIngestParts', 'createMediaIngestPartUrls', 'completeMediaIngest', 'getMediaIngestStatus'],
            $this->elevate->operations(),
        );
    }

    public function testResumesAnUploadFromAFileThatDoesNotSeek(): void
    {
        $apiClient = $this->apiClient($this->connect()->tokens);
        $request = new InitMediaIngestRequest('fox.txt', \strlen(self::FILE));
        $interrupted = new MediaFileUpload($apiClient, self::TEAM_ID, $request, self::file(self::FILE));
        $interrupted->nextChunk();
        $mediaId = $interrupted->getMediaId();
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0);
        self::assertIsArray($pair);
        fwrite($pair[1], self::FILE);
        fclose($pair[1]);

        $upload = new MediaFileUpload($apiClient, self::TEAM_ID, $request, $pair[0]);
        $upload->resume($mediaId);
        do {
            $status = $upload->nextChunk();
        } while (false === $status);

        self::assertSame(
            ['"'.md5('The quick brown ').'"', '"'.md5('fox jumps over t').'"', '"'.md5('he lazy dog.').'"'],
            array_column($this->elevate->parts($mediaId), 'eTag'),
        );
    }

    public function testCompletesAnUploadWhoseLastResponseWasLost(): void
    {
        $apiClient = $this->apiClient($this->connect()->tokens);
        $request = new InitMediaIngestRequest('fox.txt', self::CHUNK_SIZE);
        $file = self::file(substr(self::FILE, 0, self::CHUNK_SIZE));
        $interrupted = new MediaFileUpload($apiClient, self::TEAM_ID, $request, $file);
        $mediaId = $interrupted->getMediaId();
        $this->elevate->holdEveryPart($mediaId);

        $upload = new MediaFileUpload($apiClient, self::TEAM_ID, $request, $file);
        $upload->resume($mediaId);
        $status = $upload->nextChunk();

        self::assertNotFalse($status);
        self::assertSame(IngestStatus::Ingesting->value, $status->status);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function uploadsThatCannotResume(): iterable
    {
        yield 'the storage dropped the upload' => [false];
        yield 'the ingest is complete' => [true];
    }

    #[DataProvider('uploadsThatCannotResume')]
    public function testReportsAnUploadThatCannotResume(bool $isComplete): void
    {
        $apiClient = $this->apiClient($this->connect()->tokens);
        $request = new InitMediaIngestRequest('fox.txt', self::CHUNK_SIZE);
        $file = self::file(substr(self::FILE, 0, self::CHUNK_SIZE));
        $first = new MediaFileUpload($apiClient, self::TEAM_ID, $request, $file);
        $mediaId = $first->getMediaId();
        if ($isComplete) {
            $first->nextChunk();
        } else {
            $this->elevate->loseUpload($mediaId);
        }

        try {
            (new MediaFileUpload($apiClient, self::TEAM_ID, $request, $file))->resume($mediaId);
            self::fail('The upload resumed.');
        } catch (ApiException $exception) {
            self::assertTrue($exception->isNotResumable());
            self::assertSame(409, $exception->statusCode);
        }
    }

    /**
     * @return resource
     */
    private static function file(string $content)
    {
        $handle = tmpfile();
        self::assertIsResource($handle);
        fwrite($handle, $content);

        return $handle;
    }
}
