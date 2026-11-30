<?php

declare(strict_types=1);

/*
 * Runs the connect flow from a terminal: prints the authorization URL, takes the redirect URL that the browser
 * ends on, exchanges the code, reads the connected team and shows a refresh.
 *
 * Usage:
 *   ELEVATE_CLIENT_ID=... ELEVATE_KEY_ID=... ELEVATE_PRIVATE_KEY_FILE=private.pem \
 *   ELEVATE_REDIRECT_URI=https://integrator.example.com/elevate/callback php examples/connect.php
 *
 * ELEVATE_AUTH_URL, ELEVATE_API_URL and ELEVATE_SCOPE override the production defaults.
 */

use Elevate\Api\ApiClient;
use Elevate\Auth\Tokens;

require __DIR__.'/common.php';

$config = config();
$connection = connect($config, 'select:team teams:read');
echo 'The access token expires at '.$connection->tokens->expiresAt->format(\DATE_ATOM).".\n";

// An integrator stores the tokens for the user and the resource here, in place of the previous ones.
$store = static function (#[SensitiveParameter] Tokens $tokens): void {
    echo 'Refreshed. The new access token expires at '.$tokens->expiresAt->format(\DATE_ATOM).".\n";
};

$apiClient = new ApiClient($config, $connection->tokens, $store);
$team = $apiClient->teams->getTeam($connection->resourceId);
echo "The connected team is \"{$team->name}\".\n";

// Passes the tokens as expired, so that the next call refreshes first.
$expired = new Tokens(
    $apiClient->tokens()->accessToken,
    $apiClient->tokens()->refreshToken,
    new DateTimeImmutable('-1 minute'),
    $apiClient->tokens()->scopes,
);
$apiClient = new ApiClient($config, $expired, $store);
$team = $apiClient->teams->getTeam($connection->resourceId);
echo "After the refresh, the connected team is still \"{$team->name}\".\n";
echo 'The refresh token '.($apiClient->tokens()->refreshToken === $connection->tokens->refreshToken ? 'did not change' : 'changed').".\n";
