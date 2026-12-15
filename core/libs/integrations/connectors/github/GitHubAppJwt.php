<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\GitHub;

use Gaia\Libraries\Integrations\ConnectorError;

/**
 * Signs the GitHub App's JSON Web Token (RS256, PHP openssl, no library): what the App authenticates as before it asks
 * for an installation token. Issued 60 s in the past against clock drift and valid for 9 minutes, under GitHub's
 * 10-minute ceiling.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\GitHub
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class GitHubAppJwt
{
    public const BACKDATE_SECONDS = 60;
    public const LIFETIME_SECONDS = 540;

    /**
     * @var callable(): int
     */
    private $now;

    /**
     * @param callable|null $now Returns the current Unix time; defaults to time()
     */
    public function __construct(?callable $now = null)
    {
        $this->now = $now ?? 'time';
    }

    /**
     * The App's JWT.
     *
     * @param string $appId The GitHub App's id (the token's issuer)
     * @param string $privateKeyPem The App's private key, PEM encoded
     * @return string
     * @throws ConnectorError Needs attention when the App id is blank or the key cannot sign
     */
    public function sign(string $appId, string $privateKeyPem): string
    {
        if (trim($appId) === '') {
            throw ConnectorError::needsAttention('The GitHub connection has no App id.');
        }
        $key = openssl_pkey_get_private($privateKeyPem);
        if ($key === false) {
            throw ConnectorError::needsAttention('The GitHub App private key is not a readable PEM private key.');
        }
        $now = (int) ($this->now)();
        $segments = [
            self::base64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
            self::base64Url((string) json_encode([
                'iat' => $now - self::BACKDATE_SECONDS,
                'exp' => $now + self::LIFETIME_SECONDS,
                'iss' => trim($appId),
            ])),
        ];
        $signature = '';
        if (!openssl_sign(implode('.', $segments), $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw ConnectorError::needsAttention('The GitHub App private key could not sign the App token.');
        }
        $segments[] = self::base64Url($signature);

        return implode('.', $segments);
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
