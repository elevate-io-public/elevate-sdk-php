<?php

declare(strict_types=1);

namespace Elevate\SystemTests;

use Elevate\Api\MediaFileUpload;
use Elevate\Api\Model\CreateProjectRequest;
use Elevate\Api\Model\IngestStatus;
use Elevate\Api\Model\InitMediaIngestRequest;
use Elevate\Exception\TransportException;
use Elevate\SystemTests\Support\FakeElevate;

final class RetryTest extends SystemTestCase
{
    public function testReadsAgainAfterALostResponse(): void
    {
        $apiClient = $this->apiClient($this->connect()->tokens);
        $this->elevate->loseNextResponse();

        self::assertSame(FakeElevate::TEAM_NAME, $apiClient->teams->getTeam(self::TEAM_ID)->name);
        self::assertSame(['getTeam', 'getTeam'], $this->elevate->operations());
    }

    public function testWritesOnceAfterALostResponse(): void
    {
        $apiClient = $this->apiClient($this->connect()->tokens);
        $this->elevate->loseNextResponse();

        try {
            $apiClient->projects->createProject(self::TEAM_ID, new CreateProjectRequest('Election night'));
            self::fail('The call succeeded.');
        } catch (TransportException $exception) {
            self::assertNull($exception->statusCode);
            self::assertSame(['createProject'], $this->elevate->operations());
        }
    }

    public function testSendsAPartAgainAfterALostResponse(): void
    {
        $apiClient = $this->apiClient($this->connect()->tokens);
        $upload = new MediaFileUpload($apiClient, self::TEAM_ID, new InitMediaIngestRequest('fox.txt', 8), self::file('The fox.'));
        $mediaId = $upload->getMediaId();
        $this->elevate->loseNextResponse();

        self::assertNotFalse($upload->nextChunk());

        self::assertSame([1 => ['eTag' => '"'.md5('The fox.').'"', 'sizeBytes' => 8]], $this->elevate->parts($mediaId));
        self::assertCount(2, array_filter($this->elevate->requests(), static fn (array $request): bool => 'PUT' === $request['method']));
    }

    public function testCompletesTheIngestAgainAfterAFailedResponse(): void
    {
        $apiClient = $this->apiClient($this->connect()->tokens);
        $upload = new MediaFileUpload($apiClient, self::TEAM_ID, new InitMediaIngestRequest('fox.txt', 8), self::file('The fox.'));
        $this->elevate->failNextResponseOf('completeMediaIngest');

        $status = $upload->nextChunk();

        self::assertNotFalse($status);
        self::assertSame(IngestStatus::Ingesting->value, $status->status);
        self::assertSame(
            ['initMediaIngest', 'completeMediaIngest', 'completeMediaIngest', 'getMediaIngestStatus'],
            $this->elevate->operations(),
        );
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
}
