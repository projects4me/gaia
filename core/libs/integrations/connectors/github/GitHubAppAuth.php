<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\GitHub;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;

/**
 * The GitHub App credentials of a connection (PP-014: App installations over personal tokens): the App JWT, and the
 * installation token it is exchanged for, kept and reused while it has more than a minute left. The kept tokens live
 * only in this object, keyed by connection and by a hash of its App credentials, so a changed key or installation
 * never reuses an old token.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\GitHub
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class GitHubAppAuth
{
    public const REFRESH_MARGIN_SECONDS = 60;

    private GitHubApi $api;
    private GitHubAppJwt $jwt;

    /**
     * @var callable(): int
     */
    private $now;

    /**
     * @var array<string, array{0: string, 1: int}> Token and expiry by cache key
     */
    private array $tokens = [];

    /**
     * @param GitHubApi $api
     * @param GitHubAppJwt $jwt
     * @param callable|null $now Returns the current Unix time; defaults to time()
     */
    public function __construct(GitHubApi $api, GitHubAppJwt $jwt, ?callable $now = null)
    {
        $this->api = $api;
        $this->jwt = $jwt;
        $this->now = $now ?? 'time';
    }

    /**
     * The App JWT for the connection's App.
     *
     * @param ConnectorConnection $connection
     * @return string
     * @throws ConnectorError Needs attention when the App id or private key is missing or unusable
     */
    public function appToken(ConnectorConnection $connection): string
    {
        $key = $connection->secret(GitHubConnector::FIELD_PRIVATE_KEY);
        if ($key === null || trim($key) === '') {
            throw ConnectorError::needsAttention('The GitHub connection has no App private key.');
        }

        return $this->jwt->sign((string) $connection->config(GitHubConnector::FIELD_APP_ID, ''), $key);
    }

    /**
     * The connection's installation id, checked.
     *
     * @param ConnectorConnection $connection
     * @return string Digits only
     * @throws ConnectorError Needs attention when it is missing or not a number
     */
    public function installationId(ConnectorConnection $connection): string
    {
        $id = trim((string) $connection->config(GitHubConnector::FIELD_INSTALLATION_ID, ''));
        if (!ctype_digit($id)) {
            throw ConnectorError::needsAttention('The GitHub connection needs the numeric installation id of the App.');
        }

        return $id;
    }

    /**
     * An installation token for the connection: the kept one while it has more than a minute left, else a new one.
     *
     * @param ConnectorConnection $connection
     * @return string
     * @throws ConnectorError When the App credentials are unusable or GitHub refuses the exchange
     */
    public function installationToken(ConnectorConnection $connection): string
    {
        $installationId = $this->installationId($connection);
        $cacheKey = $connection->id() . ':' . hash('sha256', implode("\n", [
            (string) $connection->config(GitHubConnector::FIELD_APP_ID, ''),
            $installationId,
            (string) $connection->secret(GitHubConnector::FIELD_PRIVATE_KEY),
        ]));
        $now = (int) ($this->now)();
        if (isset($this->tokens[$cacheKey]) && $this->tokens[$cacheKey][1] - self::REFRESH_MARGIN_SECONDS > $now) {
            return $this->tokens[$cacheKey][0];
        }

        $response = $this->api->send('POST', "/app/installations/{$installationId}/access_tokens", $this->appToken($connection));
        if ($response->status() === 404) {
            throw ConnectorError::needsAttention("The GitHub App installation {$installationId} was not found; the App may have been uninstalled.", null, 404);
        }
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, 'Getting a GitHub installation token');
        }
        $body = $response->body();
        $token = $body['token'] ?? null;
        $expiresAt = is_string($body['expires_at'] ?? null) ? strtotime($body['expires_at']) : false;
        if (!is_string($token) || $token === '' || $expiresAt === false) {
            throw ConnectorError::nonRetryable('GitHub answered the installation token request without a token and expiry.');
        }
        $this->tokens[$cacheKey] = [$token, $expiresAt];

        return $token;
    }

    /**
     * Keeps the kept tokens out of dumps and logs.
     *
     * @return array
     */
    public function __debugInfo(): array
    {
        return ['tokens' => count($this->tokens)];
    }
}
