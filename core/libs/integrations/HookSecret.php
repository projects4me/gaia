<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * The secret in a connection's webhook URL (Integrations D-007). Gaia makes it, shows it once and keeps only its
 * SHA-256 hash in `Integrationconnection.hookSecret`, so a stolen database row does not let anyone post deliveries.
 * It proves only that the sender knows the URL; the connector's own signature check still runs after it.
 *
 * IssuedHookSecrets keeps the plain secrets made in a request until the response is built.
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class HookSecret
{
    /**
     * Random bytes in a secret; its text is twice as long (hex).
     */
    public const BYTES = 24;

    /**
     * A new random secret.
     * @return string
     */
    public static function generate(): string
    {
        return bin2hex(random_bytes(self::BYTES));
    }

    /**
     * @param string $secret
     * @return string The hex SHA-256 hash stored for a secret
     */
    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * Whether a presented secret is the one whose hash is stored, in constant time.
     * @param string|null $secret
     * @param string|null $storedHash
     * @return bool
     */
    public static function matches(?string $secret, ?string $storedHash): bool
    {
        if ($secret === null || $secret === '' || $storedHash === null || $storedHash === '') {
            return false;
        }

        return hash_equals($storedHash, self::hash($secret));
    }
}
