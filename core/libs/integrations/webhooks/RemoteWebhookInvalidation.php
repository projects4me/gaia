<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Webhooks;

use Gaia\MVC\Models\Integrationwebhook;
use Phalcon\Di\Di;

/**
 * Marks a connection's remote webhooks failed when its hook secret is reset (Integrations D-016): their callback URLs
 * hold the old secret, so the remote's deliveries are refused until each is registered again.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Webhooks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RemoteWebhookInvalidation
{
    public const SECRET_RESET = "The connection's webhook secret was reset, so this webhook's callback URL no longer works; register it again with the new hook URL.";

    /**
     * Mark every live webhook of the connection failed; one already failed or being removed is left as it is.
     *
     * @param  string $connectionId
     * @return int    How many webhooks were marked
     * @throws \RuntimeException When a webhook cannot be saved, so the caller's transaction rolls back.
     */
    public function afterSecretReset(string $connectionId): int
    {
        // Wait for a register job holding one of them (D-018), so the find sees the remote id it stored.
        $this->lockLive($connectionId);
        $webhooks = Integrationwebhook::find([
            'conditions' => 'connectionId = :connectionId: AND deleted = false AND status IN ({statuses:array})',
            'bind' => [
                'connectionId' => $connectionId,
                'statuses' => [RemoteWebhookStatus::PENDING, RemoteWebhookStatus::ACTIVE],
            ],
        ]);
        $marked = 0;
        foreach ($webhooks as $webhook) {
            $webhook->status = RemoteWebhookStatus::FAILED;
            $webhook->error = self::SECRET_RESET;
            if (!$webhook->save()) {
                $messages = array_map(function ($message) {
                    return (string) $message->getMessage();
                }, $webhook->getMessages());
                throw new \RuntimeException('Could not mark webhook ' . $webhook->id . ' failed: ' . implode('; ', $messages));
            }
            $marked++;
        }

        return $marked;
    }

    /**
     * @param  string $connectionId
     * @return void
     */
    protected function lockLive(string $connectionId): void
    {
        (new RemoteWebhookRows(Di::getDefault()->getShared('db')))->lockLiveForStatusChange($connectionId);
    }
}
