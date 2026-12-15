<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components\Events;

use Gaia\Libraries\Integrations\IntegrationPayload;
use Gaia\Libraries\Workflows\TriggerEventCatalog;
use Gaia\Libraries\Workflows\TriggerPayload;
use Gaia\MVC\REST\Controllers\Components\Events\Support\LiveEventEnvelope;
use Gaia\MVC\REST\Controllers\Components\Events\Support\ProjectIdResolver;

/**
 * Builds the workflow trigger events a create or update of a record raises
 * (see TriggerEventCatalog), one payload per event, in TriggerPayload's shape,
 * with the integration view of events that have a payload builder.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\MVC\REST\Controllers\Components\Events
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowTriggerPayloads
{
    /**
     * @var TriggerEventCatalog
     */
    private $catalog;

    /**
     * @var TriggerPayload
     */
    private $payloads;

    /**
     * @var ProjectIdResolver
     */
    private $resolver;

    /**
     * @var IntegrationPayload
     */
    private $integration;

    /**
     * @param TriggerEventCatalog|null $catalog
     * @param TriggerPayload|null      $payloads
     * @param ProjectIdResolver|null   $resolver
     * @param IntegrationPayload|null  $integration Adds the integration view (Integrations D-002).
     */
    public function __construct(
        ?TriggerEventCatalog $catalog = null,
        ?TriggerPayload $payloads = null,
        ?ProjectIdResolver $resolver = null,
        ?IntegrationPayload $integration = null
    ) {
        $this->catalog = $catalog ?: new TriggerEventCatalog();
        $this->payloads = $payloads ?: new TriggerPayload();
        $this->resolver = $resolver ?: new ProjectIdResolver();
        $this->integration = $integration ?: new IntegrationPayload();
    }

    /**
     * The events of a write; none when the record has no id or raises none.
     *
     * @param  mixed  $model The persisted record.
     * @param  string $on    TriggerEventCatalog::ON_CREATE or ON_UPDATE.
     * @param  array  $audit field => ['old' => ..., 'new' => ...]; empty for a create.
     * @return array[] The payloads; each names its event in `eventName`.
     */
    public function of($model, $on, array $audit)
    {
        $id = self::recordId($model);
        $modelName = is_object($model) ? (new \ReflectionClass($model))->getShortName() : null;
        if ($id === null || $modelName === null) {
            return [];
        }
        $names = $this->catalog->raisedBy($modelName, $on, $audit);
        if (!$names) {
            return [];
        }

        $projectId = $this->resolver->resolve($model);
        $record = self::record($model);
        $events = [];
        foreach ($names as $name) {
            $envelope = LiveEventEnvelope::build($name, $projectId, TriggerPayload::recordKey($modelName), $id);
            $payload = $this->payloads->forRecord($envelope, $modelName, $record, $audit);
            $events[] = $this->integration->attach($payload, $name, $modelName, $record);
        }

        return $events;
    }

    /**
     * @param  mixed $model
     * @return string|null
     */
    private static function recordId($model)
    {
        foreach (['id', 'newId'] as $field) {
            if (isset($model->$field) && $model->$field !== '') {
                return (string) $model->$field;
            }
        }

        return null;
    }

    /**
     * The record's values after the write.
     *
     * @param  mixed $model
     * @return array
     */
    private static function record($model)
    {
        $values = method_exists($model, 'toArray') ? $model->toArray() : get_object_vars($model);
        unset($values['audit']);

        return is_array($values) ? $values : [];
    }
}
