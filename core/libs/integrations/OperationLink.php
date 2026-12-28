<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

use Gaia\Libraries\Workflows\SideEffectClass;

/**
 * How an operation uses the link between a Gaia record and a remote record (Integrations D-014): it `creates` a remote
 * record of a type, and its output carries the new record's `remoteId` (and optionally `remoteKey` and `remoteUrl`),
 * or it `targets` a remote record of a type named by its input's `remoteId`, which the link may supply. The code that
 * runs the operation reads and writes the link; the connector never does (D-001).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class OperationLink
{
    public const CREATES = 'creates';
    public const TARGETS = 'targets';
    public const ROLES = [self::CREATES, self::TARGETS];

    /**
     * The business outcome every creates operation declares: the Gaia record is already linked, so no call is made.
     */
    public const ALREADY_LINKED = 'already_linked';

    /**
     * The business outcome a targets operation may declare: the Gaia record has no link, so no call is made.
     */
    public const NOT_LINKED = 'not_linked';

    /**
     * The input of a targets operation and the output of a creates operation that name the remote record.
     */
    public const REMOTE_ID = 'remoteId';
    public const REMOTE_KEY = 'remoteKey';
    public const REMOTE_URL = 'remoteUrl';

    /**
     * A remote type: lower case names joined by dots, e.g. jira.issue.
     */
    public const REMOTE_TYPE_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*$/D';

    private string $role;
    private string $remoteType;

    /**
     * @param string $role One of ROLES
     * @param string $remoteType e.g. jira.issue
     * @throws \InvalidArgumentException When a value is not valid
     */
    public function __construct(string $role, string $remoteType)
    {
        if (!in_array($role, self::ROLES, true)) {
            throw new \InvalidArgumentException('A link role is ' . implode(' or ', self::ROLES) . ', not ' . var_export($role, true) . '.');
        }
        if (!preg_match(self::REMOTE_TYPE_PATTERN, $remoteType) || strlen($remoteType) > 100) {
            throw new \InvalidArgumentException('Invalid remote type ' . var_export($remoteType, true) . '.');
        }
        $this->role = $role;
        $this->remoteType = $remoteType;
    }

    /**
     * @param string $remoteType
     * @return OperationLink
     */
    public static function creates(string $remoteType): OperationLink
    {
        return new self(self::CREATES, $remoteType);
    }

    /**
     * @param string $remoteType
     * @return OperationLink
     */
    public static function targets(string $remoteType): OperationLink
    {
        return new self(self::TARGETS, $remoteType);
    }

    /**
     * @return string One of ROLES
     */
    public function role(): string
    {
        return $this->role;
    }

    public function remoteType(): string
    {
        return $this->remoteType;
    }

    public function isCreates(): bool
    {
        return $this->role === self::CREATES;
    }

    public function isTargets(): bool
    {
        return $this->role === self::TARGETS;
    }

    /**
     * What is wrong with the declaration on an operation, null when nothing: a creates operation must be an
     * external_write whose output schema has a remoteId property; a targets operation must have a remoteId input that
     * is not required, so the link can supply it; only a targets operation may declare not_linked.
     *
     * @param OperationDescriptor $operation
     * @return string|null
     */
    public function problem(OperationDescriptor $operation): ?string
    {
        $name = $operation->name();
        if ($this->isCreates()) {
            if ($operation->sideEffect() !== SideEffectClass::EXTERNAL_WRITE) {
                return "Operation {$name} creates a remote record, so it must be " . SideEffectClass::EXTERNAL_WRITE . '.';
            }
            if (!self::hasProperty($operation->outputSchema(), self::REMOTE_ID)) {
                return "Operation {$name} creates a remote record, so its output schema must have a " . self::REMOTE_ID . ' property.';
            }
            if ($operation->declaresOutcome(self::NOT_LINKED)) {
                return "Operation {$name} creates a remote record, so it cannot declare " . self::NOT_LINKED . '.';
            }

            return null;
        }
        $input = $operation->inputSchema();
        if (!self::hasProperty($input, self::REMOTE_ID)) {
            return "Operation {$name} targets a remote record, so its input schema must have a " . self::REMOTE_ID . ' property.';
        }
        if (in_array(self::REMOTE_ID, is_array($input['required'] ?? null) ? $input['required'] : [], true)) {
            return "Operation {$name} targets a remote record, so its " . self::REMOTE_ID . ' input must not be required: the link supplies it.';
        }

        return null;
    }

    /**
     * @param array $schema
     * @param string $property
     * @return bool
     */
    private static function hasProperty(array $schema, string $property): bool
    {
        return is_array($schema['properties'] ?? null) && array_key_exists($property, $schema['properties']);
    }
}
