<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * What a connector checks an inbound webhook request against (Integrations D-007, D-018): the connection and its
 * active registrations on the remote (RegisteredWebhook), which a remote that signs over its callback URL (Trello) or
 * with a per-webhook secret (Asana) needs, and the registration the request names in its `webhook` query value, if
 * any. The webhook endpoint builds it, so a connector never reads the database.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class WebhookContext
{
    private ConnectorConnection $connection;

    /**
     * @var RegisteredWebhook[]
     */
    private array $registrations = [];
    private ?string $webhookId;

    /**
     * @param ConnectorConnection $connection
     * @param RegisteredWebhook[] $registrations The connection's active registrations
     * @param string|null $webhookId The `webhook` query value of the request, or null when it has none
     */
    public function __construct(ConnectorConnection $connection, array $registrations = [], ?string $webhookId = null)
    {
        $this->connection = $connection;
        foreach ($registrations as $registration) {
            if (!$registration instanceof RegisteredWebhook) {
                throw new \InvalidArgumentException('A webhook context holds RegisteredWebhook values only.');
            }
            $this->registrations[] = $registration;
        }
        $this->webhookId = $webhookId === '' ? null : $webhookId;
    }

    public function connection(): ConnectorConnection
    {
        return $this->connection;
    }

    /**
     * @return RegisteredWebhook[]
     */
    public function registrations(): array
    {
        return $this->registrations;
    }

    /**
     * The Integrationwebhook id the request names, whatever its state; a handshake arrives while it is still pending.
     *
     * @return string|null
     */
    public function webhookId(): ?string
    {
        return $this->webhookId;
    }

    /**
     * The active registration the request names, or null when it names none or one that is not active.
     *
     * @return RegisteredWebhook|null
     */
    public function registration(): ?RegisteredWebhook
    {
        foreach ($this->registrations as $registration) {
            if ($this->webhookId !== null && $registration->id() === $this->webhookId) {
                return $registration;
            }
        }

        return null;
    }
}
