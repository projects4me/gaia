<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Webhooks;

/**
 * A webhook delivery Gaia does not accept from its sender (Integrations D-007): an unknown or inactive connection, a
 * wrong hook secret, stored credentials that cannot be decrypted or a signature the connector does not verify. The endpoint answers all of them alike (401), so a
 * caller cannot tell which check failed; the reason is for the log.
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Webhooks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class WebhookRefused extends \RuntimeException
{
    public const UNKNOWN_CONNECTION = 'unknown_connection';
    public const INACTIVE_CONNECTION = 'inactive_connection';
    public const WRONG_SECRET = 'wrong_secret';
    public const UNKNOWN_CONNECTOR = 'unknown_connector';
    public const BAD_SIGNATURE = 'bad_signature';
    public const UNREADABLE_CREDENTIALS = 'unreadable_credentials';
    public const BAD_HANDSHAKE = 'bad_handshake';
    public const NO_PENDING_WEBHOOK = 'no_pending_webhook';

    private string $reason;

    /**
     * @param string $reason One of the constants
     */
    public function __construct(string $reason)
    {
        parent::__construct('The webhook delivery was refused.');
        $this->reason = $reason;
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
