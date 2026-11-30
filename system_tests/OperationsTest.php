<?php

declare(strict_types=1);

namespace Elevate\SystemTests;

use Elevate\Api\Model\BooleanTagValue;
use Elevate\Api\Model\ColourTagValue;
use Elevate\Api\Model\CompletedPart;
use Elevate\Api\Model\CompleteMediaIngestRequest;
use Elevate\Api\Model\Coordinates;
use Elevate\Api\Model\CoordinatesTagValue;
use Elevate\Api\Model\CreateMediaIngestPartUrlsRequest;
use Elevate\Api\Model\CreateMediaIngestPartUrlsResponse;
use Elevate\Api\Model\CreateProjectRequest;
use Elevate\Api\Model\DatetimeTagValue;
use Elevate\Api\Model\FreetextTagValue;
use Elevate\Api\Model\IngestFailure;
use Elevate\Api\Model\IngestFailureCode;
use Elevate\Api\Model\IngestStatus;
use Elevate\Api\Model\InitMediaIngestRequest;
use Elevate\Api\Model\InitMediaIngestResponse;
use Elevate\Api\Model\KeywordTagValue;
use Elevate\Api\Model\ListMediaIngestPartsResponse;
use Elevate\Api\Model\MediaIngestStatus;
use Elevate\Api\Model\PartUrl;
use Elevate\Api\Model\ProjectRole;
use Elevate\Api\Model\UploadedPart;
use Elevate\SystemTests\Support\FakeElevate;
use Elevate\SystemTests\Support\Specification;

final class OperationsTest extends SystemTestCase
{
    public function testSendsEveryOperationThatTakesAnAccessTokenAsTheSpecificationDescribesIt(): void
    {
        $apiClient = $this->apiClient($this->connect()->tokens);

        $apiClient->teams->getTeam(self::TEAM_ID);
        $project = $apiClient->projects->createProject(self::TEAM_ID, new CreateProjectRequest('Election night'))->project;
        $apiClient->projects->listProjects(self::TEAM_ID, ProjectRole::Viewer, 1, '0');
        $ingest = $apiClient->media->initMediaIngest(self::TEAM_ID, new InitMediaIngestRequest('clip.mp4', 12_000_000_000, $project->id, [
            'a' => new FreetextTagValue('freetext', 'a note'),
            'b' => new KeywordTagValue('keyword', ['election', 'night']),
            'c' => new DatetimeTagValue('datetime', '2027-01-15T08:00:00Z'),
            'd' => new BooleanTagValue('boolean', false),
            'e' => new ColourTagValue('colour', '#00ff7f'),
            'f' => new CoordinatesTagValue('coordinates', new Coordinates(51.5, -0.12)),
        ]));
        $urls = $apiClient->media->createMediaIngestPartUrls(self::TEAM_ID, $ingest->mediaId, new CreateMediaIngestPartUrlsRequest(2, 10_000));
        $this->elevate->holdEveryPart($ingest->mediaId);
        $parts = $apiClient->media->listMediaIngestParts(self::TEAM_ID, $ingest->mediaId);
        $apiClient->media->completeMediaIngest(self::TEAM_ID, $ingest->mediaId, new CompleteMediaIngestRequest(array_map(
            static fn (UploadedPart $part): CompletedPart => new CompletedPart($part->partNumber, $part->eTag),
            $parts->parts,
        )));
        $this->elevate->moveIngest($ingest->mediaId, IngestStatus::Ingesting->value, 42.5);
        $ingesting = $apiClient->media->getMediaIngestStatus(self::TEAM_ID, $ingest->mediaId);
        $this->elevate->moveIngest($ingest->mediaId, IngestStatus::Failed->value);
        $failed = $apiClient->media->getMediaIngestStatus(self::TEAM_ID, $ingest->mediaId);
        $apiClient->auth->revokeGrant();

        $partUrl = fn (int $partNumber): PartUrl => new PartUrl(
            $partNumber,
            \sprintf('%s/storage/%s/%d?expires=%d', $this->elevate->url, $ingest->mediaId, $partNumber, self::NOW + FakeElevate::PART_URL_LIFETIME_SECONDS),
            'PUT',
            ['Content-Length' => [3 === $partNumber ? '2000000000' : '5000000000'], 'Host' => [substr($this->elevate->url, \strlen('http://'))]],
        );
        self::assertEquals(new InitMediaIngestResponse($ingest->mediaId, 5_000_000_000, 3, [$partUrl(1), $partUrl(2), $partUrl(3)]), $ingest);
        self::assertEquals(new CreateMediaIngestPartUrlsResponse([$partUrl(2), $partUrl(3)]), $urls);
        self::assertEquals(new ListMediaIngestPartsResponse(5_000_000_000, 3, [
            new UploadedPart(1, 'etag-1', 5_000_000_000),
            new UploadedPart(2, 'etag-2', 5_000_000_000),
            new UploadedPart(3, 'etag-3', 2_000_000_000),
        ]), $parts);
        self::assertEquals(new MediaIngestStatus($ingest->mediaId, IngestStatus::Ingesting->value, 42.5), $ingesting);
        self::assertEquals(new MediaIngestStatus($ingest->mediaId, IngestStatus::Failed->value, null, new IngestFailure(
            IngestFailureCode::IngestFailed->value,
            FakeElevate::FAILURE_MESSAGE,
            FakeElevate::FAILURE_ACTION_URL,
        )), $failed);

        $team = '/v1/teams/'.self::TEAM_ID;
        $media = $team.'/media/'.$ingest->mediaId;
        self::assertSame([
            ['GET', $team, [], null],
            ['POST', $team.'/projects', [], ['name' => 'Election night']],
            ['GET', $team.'/projects', ['role' => 'VIEWER', 'limit' => '1', 'after' => '0'], null],
            ['POST', $team.'/media/ingest-init', [], [
                'filename' => 'clip.mp4',
                'sizeBytes' => 12_000_000_000,
                'projectId' => $project->id,
                'tags' => [
                    'a' => ['type' => 'freetext', 'value' => 'a note'],
                    'b' => ['type' => 'keyword', 'values' => ['election', 'night']],
                    'c' => ['type' => 'datetime', 'value' => '2027-01-15T08:00:00Z'],
                    'd' => ['type' => 'boolean', 'value' => false],
                    'e' => ['type' => 'colour', 'value' => '#00ff7f'],
                    'f' => ['type' => 'coordinates', 'value' => ['latitude' => 51.5, 'longitude' => -0.12]],
                ],
            ]],
            ['POST', $media.'/ingest-part-urls', [], ['chunkFrom' => 2, 'chunkTo' => 10_000]],
            ['GET', $media.'/ingest-parts', [], null],
            ['POST', $media.'/ingest-complete', [], ['parts' => [
                ['partNumber' => 1, 'eTag' => 'etag-1'],
                ['partNumber' => 2, 'eTag' => 'etag-2'],
                ['partNumber' => 3, 'eTag' => 'etag-3'],
            ]]],
            ['GET', $media.'/ingest-status', [], null],
            ['GET', $media.'/ingest-status', [], null],
            ['POST', '/v1/auth/revoke-grant', [], null],
        ], array_map(self::sent(...), \array_slice($this->elevate->requests(), 1)));

        $specification = Specification::pinned();
        $described = [];
        foreach ($specification->operations() as $operation) {
            if (null !== $specification->scopes($operation)) {
                $described[] = $operation->id;
            }
        }
        sort($described);
        $sent = array_values(array_unique($this->elevate->operations()));
        sort($sent);
        self::assertSame($described, $sent);
    }

    /**
     * @param array{method: string, uri: string, body: string} $request
     *
     * @return array{string, string, array<array-key, mixed>, mixed} the method, the path, the query and the decoded body
     */
    private static function sent(array $request): array
    {
        parse_str((string) parse_url($request['uri'], \PHP_URL_QUERY), $query);

        return [$request['method'], (string) parse_url($request['uri'], \PHP_URL_PATH), $query, json_decode($request['body'], true)];
    }
}
