<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * One active webhook Gaia registered on the remote for a connection (Integrations D-017, D-018), as a connector
 * verifies deliveries against it: the Integrationwebhook id, the scope it watches, the callback URL exactly as the
 * remote was given it (with its `webhook` marker, CallbackUrl::forWebhook) and the secret its handshake gave, decrypted.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class RegisteredWebhook
{
    private string $id;
    private string $scope;
    private string $callbackUrl;
    private ?string $handshakeSecret;

    /**
     * @param string $id The Integrationwebhook id
     * @param string $scope The remote object the webhook watches
     * @param string $callbackUrl The URL the remote posts to, as registered
     * @param string|null $handshakeSecret The secret the remote's handshake gave, decrypted, or null
     */
    public function __construct(string $id, string $scope, string $callbackUrl, ?string $handshakeSecret = null)
    {
        $this->id = $id;
        $this->scope = $scope;
        $this->callbackUrl = $callbackUrl;
        $this->handshakeSecret = $handshakeSecret;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function scope(): string
    {
        return $this->scope;
    }

    public function callbackUrl(): string
    {
        return $this->callbackUrl;
    }

    public function handshakeSecret(): ?string
    {
        return $this->handshakeSecret;
    }

    /**
     * Keeps the secrets (the handshake secret and the hook secret in the URL) out of dumps and logs.
     *
     * @return array
     */
    public function __debugInfo(): array
    {
        return [
            'id' => $this->id,
            'scope' => $this->scope,
            'callbackUrl' => Webhooks\CallbackUrl::mask($this->callbackUrl),
            'handshakeSecret' => $this->handshakeSecret === null ? null : '***',
        ];
    }

    /**
     * A registration is never serialized, so its secrets cannot reach a payload or cache.
     *
     * @return array
     * @throws \LogicException Always
     */
    public function __serialize(): array
    {
        throw new \LogicException('A registered webhook holds secrets and cannot be serialized.');
    }
}
