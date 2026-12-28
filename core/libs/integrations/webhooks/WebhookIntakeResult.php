<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Webhooks;

/**
 * What WebhookIntake did with one delivery's events (Integrations D-007, D-019): how many it stored, found already
 * stored (duplicate) and dropped as undeclared (ignored). A delivery parsed as one event (Connector::parseWebhook)
 * also has that event's status, which the endpoint has always answered with; a batch has counts only.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Webhooks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class WebhookIntakeResult
{
    private int $stored = 0;
    private int $duplicate = 0;
    private int $ignored = 0;
    private bool $batch;
    private ?string $last = null;

    /**
     * @param bool $batch True when the connector parsed the delivery as a batch (ParsesWebhookBatches)
     */
    public function __construct(bool $batch)
    {
        $this->batch = $batch;
    }

    /**
     * Count one event's outcome.
     * @param string $status WebhookIntake::STORED, DUPLICATE or IGNORED
     * @return void
     */
    public function add(string $status): void
    {
        switch ($status) {
            case WebhookIntake::STORED:
                $this->stored++;
                break;
            case WebhookIntake::DUPLICATE:
                $this->duplicate++;
                break;
            case WebhookIntake::IGNORED:
                $this->ignored++;
                break;
            default:
                throw new \InvalidArgumentException('Unknown webhook event status ' . var_export($status, true) . '.');
        }
        $this->last = $status;
    }

    public function stored(): int
    {
        return $this->stored;
    }

    public function duplicate(): int
    {
        return $this->duplicate;
    }

    public function ignored(): int
    {
        return $this->ignored;
    }

    /**
     * The one event's status for a delivery parsed as one event; null for a batch.
     * @return string|null
     */
    public function status(): ?string
    {
        return $this->batch ? null : $this->last;
    }
}
