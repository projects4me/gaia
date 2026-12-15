<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * The webhook secrets of one request, by connection id (Integrations D-007). IntegrationconnectionController marks a
 * reset that a single-record PATCH asks for; integrationconnectionBehavior issues a secret on create or on a marked
 * reset and stores only its hash; the controller takes the plain secret, once, to show it in that response. A save
 * rolled back after the secret was issued shows nothing: its response carries no record. One instance lives in the
 * request's DI (IntegrationsServiceProvider, service `SERVICE`), so nothing is kept past the request.
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class IssuedHookSecrets
{
    /**
     * The DI service that holds the request's instance.
     */
    public const SERVICE = 'issuedHookSecrets';

    /**
     * @var array<string, string> Plain secrets, by connection id
     */
    private array $issued = [];

    /**
     * @var array<string, true> Connections whose request asked for a new secret
     */
    private array $resets = [];

    /**
     * Mark that this request asks for a new secret for a connection.
     * @param string $connectionId
     * @return void
     */
    public function requestReset(string $connectionId): void
    {
        $this->resets[$connectionId] = true;
    }

    /**
     * Whether this request asked for a new secret for a connection.
     * @param string $connectionId
     * @return bool
     */
    public function isResetRequested(string $connectionId): bool
    {
        return isset($this->resets[$connectionId]);
    }

    /**
     * Make a new secret for a connection and keep it for `take`.
     * @param string $connectionId
     * @return string The secret's hash, to store
     */
    public function issue(string $connectionId): string
    {
        $secret = HookSecret::generate();
        $this->issued[$connectionId] = $secret;

        return HookSecret::hash($secret);
    }

    /**
     * The plain secret issued for a connection, once; null when none was.
     * @param string $connectionId
     * @return string|null
     */
    public function take(string $connectionId): ?string
    {
        $secret = $this->issued[$connectionId] ?? null;
        unset($this->issued[$connectionId]);

        return $secret;
    }
}
