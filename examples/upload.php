<?php

declare(strict_types=1);

/*
 * Connects a team from a terminal, lists the projects that the user can upload to, uploads a file and follows the
 * ingest to its end.
 *
 * Usage:
 *   ELEVATE_CLIENT_ID=... ELEVATE_KEY_ID=... ELEVATE_PRIVATE_KEY_FILE=private.pem \
 *   ELEVATE_REDIRECT_URI=https://integrator.example.com/elevate/callback php examples/upload.php clip.mp4
 *
 * ELEVATE_PROJECT_ID adds the media to a project. ELEVATE_AUTH_URL, ELEVATE_API_URL and ELEVATE_SCOPE override the
 * production defaults.
 */

use Elevate\Api\ApiClient;
use Elevate\Api\MediaFileUpload;
use Elevate\Api\Model\IngestStatus;
use Elevate\Api\Model\InitMediaIngestRequest;
use Elevate\Api\Model\ProjectRole;
use Elevate\Auth\Tokens;

require __DIR__.'/common.php';

$path = $argv[1] ?? null;
$size = is_string($path) ? filesize($path) : false;
$handle = is_string($path) ? fopen($path, 'r') : false;
if (!is_string($path) || false === $size || false === $handle) {
    fwrite(\STDERR, "Pass the path of a readable file.\n");
    exit(2);
}

$config = config();
$connection = connect($config, 'select:team projects:read media:write');
$teamId = $connection->resourceId;

// An integrator stores the tokens for the user and the resource here, in place of the previous ones.
$apiClient = new ApiClient($config, $connection->tokens, static function (#[SensitiveParameter] Tokens $tokens): void {});

echo "The projects that the user can upload to:\n";
$after = null;
do {
    $page = $apiClient->projects->listProjects($teamId, ProjectRole::Editor, 100, $after);
    foreach ($page->items as $item) {
        echo "  {$item->project->id}  {$item->project->name}\n";
    }
    $after = $page->nextCursor;
} while ($page->hasMoreAfter);

$projectId = getenv('ELEVATE_PROJECT_ID') ?: null;
$upload = new MediaFileUpload($apiClient, $teamId, new InitMediaIngestRequest(basename($path), $size, $projectId), $handle);
// An integrator stores the media id here, to follow the ingest in a later request.
echo "Uploading media {$upload->getMediaId()}.\n";

$status = $upload->upload(static function (int $sentBytes) use ($size): void {
    echo "  {$sentBytes} of {$size} bytes\n";
});
fclose($handle);

$final = [IngestStatus::Completed->value, IngestStatus::Failed->value];
while (!in_array($status->status, $final, true)) {
    echo "  {$status->status}".(null === $status->progressPercentage ? '' : " {$status->progressPercentage}%")."\n";
    sleep(5);
    $status = $apiClient->media->getMediaIngestStatus($teamId, $upload->getMediaId());
}

if (null !== $status->failure) {
    fwrite(\STDERR, "The ingest failed with {$status->failure->code}.\n");
    if (null !== $status->failure->actionUrl) {
        fwrite(\STDERR, "The user resolves it at {$status->failure->actionUrl}\n");
    }
    exit(1);
}
echo "The media is ready.\n";
