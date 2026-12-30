<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

use Gaia\Libraries\Transform\ExpressionValidator;
use Gaia\Libraries\Transform\TransformCatalog;
use Gaia\Libraries\Transform\TransformError;
use Gaia\Libraries\Transform\TransformLimits;
use Gaia\Libraries\Workflows\ConnectorAction;
use Gaia\Libraries\Workflows\NodeKindCatalog;

/**
 * Checks the default mappings a connector declares (Integrations D-028), for ConnectorRegistry when it resolves the
 * connector: a trigger's defaultMappings name native action kinds and only their config fields; an operation's
 * defaultInputs name the record types an integration payload is built for (PayloadBuilders) and only inputs of its
 * input schema. Every value is text (brace text over the run's values) or a transform expression tree the current
 * catalog accepts.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class ConnectorDefaults
{
    private NodeKindCatalog $kinds;

    /**
     * @var ExpressionValidator|null Built on the first tree, then reused.
     */
    private ?ExpressionValidator $validator = null;

    /**
     * @var string[]|null The record types with an integration payload, found on the first operation
     */
    private ?array $recordTypes = null;

    /**
     * @param NodeKindCatalog|null $kinds
     */
    public function __construct(?NodeKindCatalog $kinds = null)
    {
        $this->kinds = $kinds ?? new NodeKindCatalog();
    }

    /**
     * The first problem with a trigger's default mappings, or null when there is none.
     *
     * @param TriggerDescriptor $trigger
     * @return string|null
     */
    public function triggerProblem(TriggerDescriptor $trigger): ?string
    {
        foreach ($trigger->defaultMappings() as $kind => $config) {
            $where = "trigger {$trigger->eventType()} defaultMappings.{$kind}";
            if ($kind === ConnectorAction::KIND || !$this->kinds->has(NodeKindCatalog::ACTION, $kind)) {
                return "{$where}: {$kind} is not a native action kind.";
            }
            $problem = $this->mapProblem($where, $config, array_keys($this->kinds->configFields(NodeKindCatalog::ACTION, $kind)), 'a config field of ' . $kind);
            if ($problem !== null) {
                return $problem;
            }
        }

        return null;
    }

    /**
     * The first problem with an operation's default inputs, or null when there is none.
     *
     * @param OperationDescriptor $operation
     * @return string|null
     */
    public function operationProblem(OperationDescriptor $operation): ?string
    {
        $recordTypes = $this->recordTypes();
        $schema = $operation->inputSchema();
        $inputs = isset($schema['properties']) && is_array($schema['properties']) ? array_keys($schema['properties']) : [];
        foreach ($operation->defaultInputs() as $recordType => $map) {
            $where = "operation {$operation->name()} defaultInputs.{$recordType}";
            if (!in_array($recordType, $recordTypes, true)) {
                return "{$where}: {$recordType} is not a record type with an integration payload (" . implode(', ', $recordTypes) . ').';
            }
            $problem = $this->mapProblem($where, $map, $inputs, 'an input of ' . $operation->name());
            if ($problem !== null) {
                return $problem;
            }
        }

        return null;
    }

    /**
     * The record types an integration payload is built for, lower case: e.g. issue, milestone.
     *
     * @return string[]
     */
    private function recordTypes(): array
    {
        if ($this->recordTypes === null) {
            $types = [];
            foreach ((new PayloadBuilders())->all() as $builder) {
                $types[] = strtolower($builder->resourceType());
            }
            $this->recordTypes = array_values(array_unique($types));
        }

        return $this->recordTypes;
    }

    /**
     * @param string $where
     * @param array $map field => value
     * @param string[] $fields The names the map may use
     * @param string $what What a name must be, for the message
     * @return string|null
     */
    private function mapProblem(string $where, array $map, array $fields, string $what): ?string
    {
        foreach ($map as $field => $value) {
            if (!in_array($field, $fields, true)) {
                return "{$where}.{$field}: {$field} is not {$what}.";
            }
            $problem = $this->valueProblem("{$where}.{$field}", $value);
            if ($problem !== null) {
                return $problem;
            }
        }

        return null;
    }

    /**
     * @param string $where
     * @param mixed $value
     * @return string|null
     */
    private function valueProblem(string $where, $value): ?string
    {
        if (is_string($value) && trim($value) !== '') {
            return null;
        }
        if (!NodeKindCatalog::isTree($value)) {
            return "{$where} must be text or an {\"expr\": tree}.";
        }
        try {
            $this->validator()->validate($value['expr'], TransformCatalog::VERSION);
        } catch (TransformError $e) {
            $path = $e->path() === '' ? "{$where}.expr" : "{$where}.expr.{$e->path()}";

            return "{$path}: {$e->errorCode()}: {$e->getMessage()}";
        }

        return null;
    }

    /**
     * @return ExpressionValidator
     */
    private function validator(): ExpressionValidator
    {
        if ($this->validator === null) {
            $this->validator = new ExpressionValidator(TransformCatalog::discover(), TransformLimits::fromSettings());
        }

        return $this->validator;
    }
}
