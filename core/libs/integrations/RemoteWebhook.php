<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * A webhook a connector created on its remote (RegistersWebhooks, Integrations D-017): the id the remote gave it,
 * which removing it needs. It fits Integrationwebhook.remoteWebhookId.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class RemoteWebhook
{
    public const ID_MAX = 255;

    private string $id;

    /**
     * @param string $id
     * @throws \InvalidArgumentException When the id is empty or longer than ID_MAX
     */
    public function __construct(string $id)
    {
        $id = trim($id);
        if ($id === '' || strlen($id) > self::ID_MAX) {
            throw new \InvalidArgumentException('A remote webhook id must be 1 to ' . self::ID_MAX . ' bytes.');
        }
        $this->id = $id;
    }

    /**
     * @return string
     */
    public function id(): string
    {
        return $this->id;
    }
}
