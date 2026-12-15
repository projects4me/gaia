<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * The integration view of a workflow event payload (Integrations D-002).
 *
 * At event time `attach` builds it with the event's PayloadBuilder and keeps
 * it under `integration` in the payload stored with the outbox row, next to
 * today's payload. At run start `inputsFor` gives an integration flow the
 * event envelope with that view (`resource`, `changes`), and gives a business
 * workflow today's payload; the stored view never reaches a business run.
 * An integration flow on an event without a view (no builder, or a row stored
 * before the view existed) gets the envelope with a null `resource` and no
 * `changes`: it never falls back to the full record.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IntegrationPayload
{
    /**
     * The payload key the integration view is stored under.
     */
    public const KEY = 'integration';

    /**
     * Envelope keys an integration flow gets as they are.
     */
    private const ENVELOPE = ['eventId', 'eventName', 'occurredAt', 'projectId', 'actor'];

    /**
     * @var PayloadBuilders
     */
    private $builders;

    /**
     * @param PayloadBuilders|null $builders
     */
    public function __construct(?PayloadBuilders $builders = null)
    {
        $this->builders = $builders ?: new PayloadBuilders();
    }

    /**
     * The payload with its integration view, when the event has a builder.
     *
     * @param  array  $payload   The event's workflow payload (TriggerPayload::forRecord).
     * @param  string $eventName
     * @param  string $model     Model name, e.g. `Issue`.
     * @param  array  $record    The record's values after the change.
     * @return array
     */
    public function attach(array $payload, string $eventName, string $model, array $record): array
    {
        $builder = $this->builders->forEvent($eventName, $model);
        if ($builder === null) {
            return $payload;
        }
        $changes = isset($payload['changes']) && is_array($payload['changes']) ? $payload['changes'] : [];
        $payload[self::KEY] = [
            'resource' => $builder->build($record),
            'changes' => $builder->changes($changes),
        ];

        return $payload;
    }

    /**
     * A run's inputs from a stored event payload, by whether the workflow is an integration flow.
     *
     * @param  array    $payload         The stored payload, as the run starter completed it.
     * @param  bool     $integrationFlow Whether the workflow's kind is `integration_flow`.
     * @param  string[] $carry           Further keys an integration flow keeps (e.g. the loop guard's).
     * @return array
     */
    public function inputsFor(array $payload, bool $integrationFlow, array $carry = []): array
    {
        $view = isset($payload[self::KEY]) && is_array($payload[self::KEY]) ? $payload[self::KEY] : [];
        unset($payload[self::KEY]);
        if (!$integrationFlow) {
            return $payload;
        }

        $inputs = array_intersect_key($payload, array_flip(array_merge(self::ENVELOPE, $carry)));
        $inputs['resource'] = isset($view['resource']) && is_array($view['resource']) ? $view['resource'] : null;
        $inputs['changes'] = isset($view['changes']) && is_array($view['changes']) ? $view['changes'] : [];

        return $inputs;
    }
}
