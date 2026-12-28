<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Webhooks;

use Gaia\Libraries\Integrations\RegisteredWebhook;
use Gaia\Libraries\Integrations\WebhookContext;
use Gaia\Libraries\Utils\SettingsCipher;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * The webhook endpoint's reads and its one write of `integration_webhooks` (Integrations D-018): the context a
 * connector checks a request against (the connection's active registrations, their handshake secrets decrypted) and
 * the handshake secret stored, encrypted, on the pending webhook a handshake names. Like the jobs' writes
 * (RemoteWebhookRows) they skip the model's behaviours: the write is the system's, and it names the status it expects.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Webhooks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WebhookRegistrations
{
    private AdapterInterface $db;
    private ?SettingsCipher $cipher;

    /**
     * @param AdapterInterface $db
     * @param SettingsCipher|null $cipher The configured key when null
     */
    public function __construct(AdapterInterface $db, ?SettingsCipher $cipher = null)
    {
        $this->db = $db;
        $this->cipher = $cipher;
    }

    /**
     * The context for a request to the target's connection that names $webhookId (or none, '').
     *
     * @param WebhookTarget $target
     * @param string $webhookId The request's `webhook` query value
     * @return WebhookContext
     */
    public function context(WebhookTarget $target, string $webhookId): WebhookContext
    {
        $rows = $this->db->fetchAll(
            'SELECT id, scope, "callbackUrl", "handshakeSecret" FROM integration_webhooks'
            . ' WHERE "connectionId" = ? AND status = ? AND deleted = false ORDER BY id',
            Enum::FETCH_ASSOC,
            [$target->connectionId(), RemoteWebhookStatus::ACTIVE]
        );
        $registrations = [];
        foreach ($rows as $row) {
            $registrations[] = new RegisteredWebhook(
                (string) $row['id'],
                (string) $row['scope'],
                CallbackUrl::forWebhook((string) $row['callbackUrl'], (string) $row['id']),
                $this->open($row['handshakeSecret'] ?? null)
            );
        }

        return new WebhookContext($target->connection(), $registrations, $webhookId);
    }

    /**
     * Store a handshake's secret, encrypted, on the connection's pending webhook $webhookId. It does not wait for the
     * register job that holds the row FOR KEY SHARE (RemoteWebhookRows::claim): it changes no key column. A later
     * handshake (a retried registration) replaces it.
     *
     * @param string $connectionId
     * @param string $webhookId
     * @param string $secret The plain secret
     * @return bool Whether there was such a webhook
     * @throws \RuntimeException When no encryption key is configured
     */
    public function storeHandshakeSecret(string $connectionId, string $webhookId, string $secret): bool
    {
        if ($webhookId === '') {
            return false;
        }
        $this->db->execute(
            'UPDATE integration_webhooks SET "handshakeSecret" = ?, "dateModified" = ?'
            . ' WHERE id = ? AND "connectionId" = ? AND status = ? AND deleted = false',
            [$this->cipher()->encrypt($secret), gmdate('Y-m-d H:i:s'), $webhookId, $connectionId, RemoteWebhookStatus::PENDING]
        );

        return $this->db->affectedRows() === 1;
    }

    /**
     * A stored handshake secret, decrypted; one that cannot be read counts as none, so a signature over it fails.
     *
     * @param mixed $stored
     * @return string|null
     */
    private function open($stored): ?string
    {
        if (!is_string($stored) || $stored === '') {
            return null;
        }
        try {
            return $this->cipher()->decrypt($stored);
        } catch (\RuntimeException $e) {
            return null;
        }
    }

    private function cipher(): SettingsCipher
    {
        if ($this->cipher === null) {
            $this->cipher = SettingsCipher::fromConfig();
        }

        return $this->cipher;
    }
}
