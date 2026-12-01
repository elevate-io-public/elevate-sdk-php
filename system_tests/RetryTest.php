<?php

declare(strict_types=1);

namespace Elevate\SystemTests;

use Elevate\Api\Model\CreateProjectRequest;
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
}
