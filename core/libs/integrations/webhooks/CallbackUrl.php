<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Webhooks;

use Gaia\Libraries\Integrations\HookSecret;
use Gaia\Libraries\Integrations\HookUrl;

/**
 * The callback URL of a webhook registered on a remote system (Integrations D-016): the connection's hook URL
 * (HookUrl, Integrations D-007) made absolute by the client, which alone knows the plain secret. problem() says why a
 * URL is not one; mask() hides its secret for a response.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Webhooks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class CallbackUrl
{
    public const MASK = '***';
    public const MAX_LENGTH = 2048;

    public const NOT_HTTPS = 'callbackUrl must be an absolute https URL with a host.';
    public const WRONG_PATH = 'callbackUrl must point at ' . HookUrl::PATH . '.';
    public const EXTRA_QUERY = 'callbackUrl\'s query must hold only the connection and secret values, once each.';
    public const WRONG_CONNECTION = 'callbackUrl must name this connection in its connection query value.';
    public const WRONG_SECRET = "callbackUrl's secret does not match the connection's webhook secret; reset it on the connection to get a new hook URL.";

    /**
     * Why $url is not the hook URL of the connection, or null when it is.
     *
     * @param  mixed       $url
     * @param  string      $connectionId
     * @param  string|null $storedHash   The connection's hookSecret (HookSecret::hash of the plain secret)
     * @return string|null
     */
    public static function problem($url, string $connectionId, ?string $storedHash): ?string
    {
        if (!is_string($url) || $url === '' || strlen($url) > self::MAX_LENGTH || preg_match('/\s/', $url)) {
            return self::NOT_HTTPS;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || trim((string) ($parts['host'] ?? '')) === ''
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
        ) {
            return self::NOT_HTTPS;
        }
        if (($parts['path'] ?? '') !== HookUrl::PATH) {
            return self::WRONG_PATH;
        }
        // Only the canonical keys, so mask() finds the secret however parse_str would read it.
        $keys = array_map(static function (string $pair): string {
            return explode('=', $pair, 2)[0];
        }, explode('&', (string) ($parts['query'] ?? '')));
        sort($keys);
        $canonical = [HookUrl::CONNECTION, HookUrl::SECRET];
        sort($canonical);
        if ($keys !== $canonical) {
            return self::EXTRA_QUERY;
        }
        $query = self::query($parts['query'] ?? '');
        if (($query[HookUrl::CONNECTION] ?? null) !== $connectionId) {
            return self::WRONG_CONNECTION;
        }
        $secret = $query[HookUrl::SECRET] ?? null;
        if (!is_string($secret) || !HookSecret::matches($secret, $storedHash)) {
            return self::WRONG_SECRET;
        }

        return null;
    }

    /**
     * The URL Gaia registers on the remote for one Integrationwebhook (Integrations D-018): its stored callback URL
     * (checked by problem()) with the webhook's id added as the `webhook` query value, so a handshake or delivery
     * names the row it is for. The secret is left as it is, so mask() still finds it.
     *
     * @param  string $url       The webhook's stored callbackUrl
     * @param  string $webhookId
     * @return string
     */
    public static function forWebhook(string $url, string $webhookId): string
    {
        $end = strpos($url, '#');
        $base = $end === false ? $url : substr($url, 0, $end);

        return $base . (strpos($base, '?') === false ? '?' : '&')
            . HookUrl::WEBHOOK . '=' . rawurlencode($webhookId);
    }

    /**
     * $url with its secret query value replaced by MASK; any other value is returned as it is.
     *
     * @param  mixed $url
     * @return mixed
     */
    public static function mask($url)
    {
        if (!is_string($url) || $url === '') {
            return $url;
        }
        $start = strpos($url, '?');
        if ($start === false) {
            return $url;
        }
        $end = strpos($url, '#', $start);
        $tail = $end === false ? '' : substr($url, $end);
        $raw = $end === false ? substr($url, $start + 1) : substr($url, $start + 1, $end - $start - 1);
        $pairs = explode('&', $raw);
        foreach ($pairs as $index => $pair) {
            // parse_str drops leading spaces from a key, so " secret" is the secret too.
            $key = ltrim(urldecode(explode('=', $pair, 2)[0]), ' ');
            // parse_str reads "secret[]" or "secret[x]" as the secret too.
            if ($key === HookUrl::SECRET || strpos($key, HookUrl::SECRET . '[') === 0) {
                $pairs[$index] = HookUrl::SECRET . '=' . self::MASK;
            }
        }

        return substr($url, 0, $start) . '?' . implode('&', $pairs) . $tail;
    }

    /**
     * @param  string $query
     * @return array
     */
    private static function query(string $query): array
    {
        $values = [];
        parse_str($query, $values);

        return $values;
    }
}
