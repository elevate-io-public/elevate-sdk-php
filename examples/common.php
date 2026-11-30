<?php

declare(strict_types=1);

// What the examples share: the environment, the client configuration and the connect flow from a terminal.

use Elevate\Auth\Connection;
use Elevate\Auth\TokenClient;
use Elevate\Config;

require __DIR__.'/../vendor/autoload.php';

function env(string $name, ?string $default = null): string
{
    $value = getenv($name);
    if (false === $value || '' === $value) {
        if (null === $default) {
            fwrite(\STDERR, "Set {$name}.\n");
            exit(2);
        }

        return $default;
    }

    return $value;
}

function config(): Config
{
    $privateKey = file_get_contents(env('ELEVATE_PRIVATE_KEY_FILE'));
    if (false === $privateKey) {
        fwrite(\STDERR, "The private key file is not readable.\n");
        exit(2);
    }

    return new Config(
        env('ELEVATE_CLIENT_ID'),
        $privateKey,
        env('ELEVATE_KEY_ID'),
        env('ELEVATE_AUTH_URL', Config::PRODUCTION_AUTH_URL),
        env('ELEVATE_API_URL', Config::PRODUCTION_API_URL),
    );
}

/**
 * Prints the authorization URL, takes the redirect URL that the browser ends on and exchanges the code.
 */
function connect(Config $config, string $defaultScope): Connection
{
    $redirectUri = env('ELEVATE_REDIRECT_URI');
    $tokenClient = new TokenClient($config);
    $request = $tokenClient->authorizationRequest($redirectUri, explode(' ', env('ELEVATE_SCOPE', $defaultScope)));

    echo "Open this URL, sign in and choose a team:\n\n{$request->url}\n\n";
    echo 'Paste the URL that the browser was redirected to: ';

    parse_str((string) parse_url(trim((string) fgets(\STDIN)), \PHP_URL_QUERY), $query);
    if (($query['state'] ?? null) !== $request->state) {
        fwrite(\STDERR, "The state does not match.\n");
        exit(1);
    }
    if (isset($query['error'])) {
        fwrite(\STDERR, 'The authorization failed: '.json_encode($query['error'])."\n");
        exit(1);
    }
    if (!is_string($query['code'] ?? null)) {
        fwrite(\STDERR, "The redirect URL carries no code.\n");
        exit(1);
    }

    $connection = $tokenClient->exchangeCode($query['code'], $redirectUri, $request->codeVerifier);
    echo "\nConnected {$connection->resourceType} {$connection->resourceId}.\n";
    echo 'Scopes: '.implode(' ', $connection->tokens->scopes)."\n";

    return $connection;
}
