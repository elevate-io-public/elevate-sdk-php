# elevate.io SDK for PHP

A PHP client for the elevate.io public API.

It requires PHP 8.3 or later with the `curl` and `openssl` extensions. It installs one package, `firebase/php-jwt`.

## Install

```
composer config repositories.elevate-sdk-php vcs https://github.com/elevate-io-public/elevate-sdk-php
composer require elevate-io/elevate-sdk-php
```

## Configure

```php
use Elevate\Auth\TokenClient;
use Elevate\Config;

$config = new Config(
    clientId: 'the client id that elevate.io issued',
    privateKey: file_get_contents('/path/to/private-key.pem'),
    keyId: 'the kid of that key in your JWKS',
    authUrl: Config::PRODUCTION_AUTH_URL,   // the default
    apiUrl: Config::PRODUCTION_API_URL,     // the default
);
$tokenClient = new TokenClient($config);
```

- The private key is an RSA key or a P-256 key in PEM format.
- The `authUrl` and `apiUrl` arguments select the environment. Without them the SDK calls production. For a test
  environment, pass the two URLs that elevate.io gave you with the client id.
- Each is an `https` URL. An `http` URL passes only for `localhost`, `127.0.0.1` or `[::1]`, so that the SDK can run
  against a local test server.
- The SDK sends its requests with `curl`. To use your own HTTP client, pass an `Elevate\Http\HttpClient` to
  `TokenClient` and `ApiClient`.

## Start the authorization

```php
$request = $tokenClient->authorizationRequest($redirectUri, ['select:team', 'teams:read']);

// Store $request->state and $request->codeVerifier in the user's session.
// Open $request->url in a popup.
```

- `select:team` asks the user to choose a team to connect.
- Only the owner of a team can connect it, and a team has one owner. The owner cannot choose a team that they have
  already connected: elevate.io shows it as "Already connected.".
- `$apiClient->auth->revokeGrant()` ends the connection of the tokens that call it, and no other. The user can then
  connect the team again.
- The SDK adds the `openid` and `offline_access` scopes, PKCE and the `state` value.

## Exchange the authorization code

Your redirect endpoint receives `code` and `state`. Check `state` against the stored state, then exchange the code:

```php
$connection = $tokenClient->exchangeCode($code, $redirectUri, $codeVerifier);

$connection->resourceType;          // 'team'
$connection->resourceId;            // the id of the team that the user connected
$connection->tokens;                // accessToken, refreshToken, expiresAt and scopes: store all four
```

## Call the API

`ApiClient` calls the API for one connection. It takes the stored tokens and a function that stores new ones:

```php
use Elevate\Api\ApiClient;
use Elevate\Auth\Tokens;

$apiClient = new ApiClient($config, $storedTokens, function (#[\SensitiveParameter] Tokens $tokens) use ($store): void {
    $store->replace($userId, $teamId, $tokens);
});

$team = $apiClient->teams->getTeam($teamId);
$team->name;
```

- The operations are grouped by the tags of the API specification: `teams`, `projects`, `media` and `auth`. They
  take and return the objects in `Elevate\Api\Model`.
- `ApiClient` refreshes the access token before it expires and when the API answers 401. It then calls the function
  with the new tokens.
- The function must store the tokens before it returns: the previous refresh token stops working after 60 seconds.
  If the function throws, read the tokens from `$apiClient->tokens()`.
- Run one refresh at a time for each connection. See [Refresh from several processes](#refresh-from-several-processes).
- A failed refresh throws from the call. See [Errors](#errors).
- A response holds an enum value as a string, so that a new value in the API does not break the SDK. Compare it as
  in `$status->status === IngestStatus::Completed->value`.

## List and create projects

```php
use Elevate\Api\Model\CreateProjectRequest;
use Elevate\Api\Model\ProjectRole;

$after = null;
do {
    $page = $apiClient->projects->listProjects($teamId, ProjectRole::Editor, 100, $after);
    foreach ($page->items as $item) {
        $item->project->id;
        $item->project->name;
        $item->permissions->role;   // 'EDITOR', 'REVIEWER' or 'VIEWER'
    }
    $after = $page->nextCursor;
} while ($page->hasMoreAfter);

$created = $apiClient->projects->createProject($teamId, new CreateProjectRequest('Election night'));
```

- The list returns one page. While `hasMoreAfter` is true, pass `nextCursor` as `after` to read the next page.
- The user can upload to the projects where the role is `EDITOR`. `ProjectRole::Editor` limits the list to those
  projects. Without a role, the list holds every project that the user can see.
- These calls need the `projects:read` and `projects:write` scopes.

## Upload a file

`MediaFileUpload` uploads one file into the team. Open the file and call `upload()`, which returns the status of the
ingest:

```php
use Elevate\Api\MediaFileUpload;
use Elevate\Api\Model\InitMediaIngestRequest;

$handle = fopen($path, 'r');
$upload = new MediaFileUpload($apiClient, $teamId, new InitMediaIngestRequest('clip.mp4', filesize($path), $projectId), $handle);

$status = $upload->upload(static function (int $sentBytes): void {
    // Report the progress here.
});
fclose($handle);
```

- The first call of `getMediaId()` or `upload()` starts the ingest. It throws an `ApiException` with the error code
  `PAYMENT_REQUIRED` when the user's storage has no room for the file.
- elevate.io sets the chunk size. `upload()` sends the file chunk by chunk and calls the function after each chunk,
  with the number of bytes sent. After the last chunk it completes the ingest and returns its status.
- To act between two chunks, call `nextChunk()` in place of `upload()`. It sends one chunk, and returns `false` while
  the file has more chunks, then the status of the ingest.
- The file is any open stream that PHP reads, such as a local file or a remote stream. Its size must be the
  `sizeBytes` of the request.
- The upload reads each chunk from a local file as it sends it, so PHP does not hold a chunk in memory.
- A remote stream usually does not seek. The upload then reads it from its first byte, and copies each chunk into a
  temporary stream before it sends it. PHP keeps that stream on disk: allow the size of one chunk for each upload.
- `getProgress()` returns the number of bytes sent, and `getMediaId()` the id of the media.
- Leave the project out to add the media to the team without a project.
- The upload needs the `media:write` scope.

### Resume an upload

Store `$upload->getMediaId()` when the upload starts. To continue the upload in another process, build it again for
the same file and call `resume()`:

```php
$handle = fopen($path, 'r');
$upload = new MediaFileUpload($apiClient, $teamId, new InitMediaIngestRequest('clip.mp4', filesize($path), $projectId), $handle);

$upload->resume($storedMediaId);
$status = $upload->upload();
fclose($handle);
```

- `resume()` asks elevate.io which parts it holds. `upload()` then sends the file on from the first part that
  elevate.io lacks, and `getProgress()` returns the offset of that part.
- When elevate.io holds the whole file, `upload()` only completes the ingest and returns its status.
- Open a remote stream again from its first byte to resume. The upload reads past the parts that elevate.io holds,
  so it downloads those bytes again.
- When a call of `resume()` or `upload()` throws a `TransportException`, call it again. The upload has then already
  sent the request again as [Retries](#retries) describes.
- A part URL expires after some hours. The upload then requests fresh URLs and sends the chunk again.
- `resume()` throws an `ApiException` where `isNotResumable()` is true when elevate.io no longer holds the upload, or
  the ingest is already complete. Read the ingest status to tell the two apart. See [Errors](#errors).

### Follow the ingest

elevate.io processes the file after the upload. Store the media id, then read the status until the ingest ends:

```php
use Elevate\Api\Model\IngestStatus;

$status = $apiClient->media->getMediaIngestStatus($teamId, $mediaId);

$status->status;               // 'AWAITING_UPLOAD', 'INGESTING', 'COMPLETED' or 'FAILED'
$status->progressPercentage;   // set while the status is 'INGESTING'
$status->failure?->code;       // set when the status is 'FAILED'
$status->failure?->actionUrl;  // show the link to the user when it is set
```

- The status can stay `AWAITING_UPLOAD` for a short time after the upload.
- Read the status every few seconds until it is `IngestStatus::Completed->value` or `IngestStatus::Failed->value`.

## Retries

`ApiClient` and `MediaFileUpload` send a failed request again. The `RetryPolicy` of the `Config` says how often and
how long they wait:

```php
use Elevate\RetryPolicy;

$config = new Config($clientId, $privateKey, $keyId, retryPolicy: new RetryPolicy(retries: 5, maxDelaySeconds: 30.0));
```

- By default the SDK retries three times. It waits one second before the first retry and doubles the wait each time,
  up to 60 seconds. It moves each wait at random by up to half, so that clients do not retry together.
- `new RetryPolicy(retries: 0)` sends each request once.

| Request | Sent again after |
| --- | --- |
| A call that reads, a call that the specification marks as idempotent (`completeMediaIngest` and `createMediaIngestPartUrls`), and a part of an upload | A failure in transit, or a status of 429, 500, 502, 503 or 504 |
| Any other call that writes, such as `createProject` or `initMediaIngest` | A failure to connect, or a status of 429. elevate.io may have acted on the request after any other failure. |

- When a response carries a `Retry-After` header, the SDK waits at least that long before the retry. When the header
  asks for more than `maxDelaySeconds`, the SDK does not retry and the call throws.
- The SDK does not retry a token request. See [Errors](#errors).
- `MediaFileUpload` allows each attempt to send a part one hour. With the default policy, a call of `nextChunk()` can
  therefore last about four hours before it throws.
- Your own `HttpClient` marks a failure to connect with the `isConnectFailure` argument of `HttpClientException`.

## Refresh from several processes

A refresh token works once, and elevate.io accepts it for 60 seconds more:

- Within the 60 seconds, each refresh with it returns another pair of tokens, and every pair works.
- After the 60 seconds, a refresh with it fails with `invalid_grant` and ends the connection. No refresh token of the
  connection works again, and the user must reconnect.

Two processes that refresh one connection with the same refresh token more than 60 seconds apart therefore lose the
connection.

To refresh in one process at a time, pass `aroundRefresh` to `ApiClient`. It runs in place of each refresh:

```php
$apiClient = new ApiClient($config, $storedTokens, $onRefresh, aroundRefresh: function (
    #[\SensitiveParameter] Tokens $held,
    \Closure $refresh,
) use ($store, $lock): Tokens {
    $lock->acquire();
    try {
        $stored = $store->read($userId, $teamId);

        return $stored->refreshToken === $held->refreshToken ? $refresh($stored) : $stored;
    } finally {
        $lock->release();
    }
});
```

- `$held` holds the tokens that the client has. `$refresh` refreshes from the tokens that you pass, calls the
  `$onRefresh` function with the new tokens and returns them.
- Read the stored tokens inside the lock. When another process has replaced them, return them: the client then
  sends them without a refresh.
- Use a lock that every process of the connection shares, such as a database row lock.

## Refresh without `ApiClient`

To send your own API requests, refresh with `TokenClient`:

```php
$tokens = $tokenClient->refresh($storedTokens->refreshToken);

// Replace the stored tokens with $tokens.
```

## Errors

Every exception implements `Elevate\Exception\ElevateException`.

| Exception | Meaning | Action |
| --- | --- | --- |
| `TokenRequestException` | elevate.io refused the token request. `error` holds the OAuth2 error code and `statusCode` the HTTP status. | <ul><li>`isInvalidGrant()` on a refresh: the connection is revoked. Discard the refresh token and offer a reconnect.</li></ul> |
| `ApiException` | The API refused the request. `errorCode` holds the error code and `statusCode` the HTTP status. | <ul><li>`isNotGranted()`: the connection does not cover the resource, or the user revoked it. Keep the refresh token until a refresh fails with `isInvalidGrant()`.</li><li>`isPlanNotEligible()`: tell the user and keep the refresh token.</li><li>`isInvalidToken()`: report it to elevate.io.</li><li>`isNotResumable()`: read the ingest status. When it stays `AWAITING_UPLOAD`, start a new upload of the whole file.</li><li>Show `actionUrl` to the user when it is set.</li></ul> |
| `ValidationException` | The request is invalid. `errors` holds the `path` and the `code` of each invalid part. | Correct the request. |
| `TransportException` | The request failed in transit, or elevate.io failed with a status of 500 or more. `statusCode` holds the HTTP status, or null without a response. | <ul><li>The SDK has already sent a call that reads again, an idempotent call and a part of an upload, as [Retries](#retries) describes.</li><li>The SDK sends any other call that writes once, unless the connection failed. Such a call may have taken effect: check before sending it again.</li><li>In an upload, call `upload()` again, or resume the upload later.</li><li>Retry a refresh within 60 seconds, with the same refresh token.</li><li>Do not retry a code exchange: start a new authorization.</li></ul> |
| `UnexpectedResponseException` | The SDK cannot read the response. `statusCode` holds the HTTP status. | Report it to elevate.io. |

## Examples

- `examples/connect.php` connects a team, reads it and refreshes the tokens, from a terminal.
- `examples/upload.php` connects a team, lists its projects, uploads a file and follows the ingest to its end.

## Development

```
composer install
composer test
composer analyse
composer style
```

### Generated code

`src/Api/Operations.php`, `src/Api/Operations` and `src/Api/Model` are generated from `openapi/openapi-spec.yaml`. Do
not edit them.

- `composer generate` writes them again.
- `ELEVATE_SPEC_URL=... composer sync-spec` fetches the specification from the URL, then generates.
- CI fails when the committed code differs from the generated code.
- The Specification workflow compares the pinned specification with the one that production serves on each working
  day. It opens a pull request when they differ, or an issue where the organisation forbids that.
- An operation with `x-elevate-idempotent: true` in the specification has the same effect when elevate.io receives it
  twice. The generated method tells the client, which then retries it as it does a call that reads.
- The generator, `generator/Generator.php`, throws on a construct that it does not support, such as `allOf`.
