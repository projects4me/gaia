<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Meta;

/**
 * A resource that opens create to service tokens (`'create'` in `acl.service.actions`, D-076). A service request has
 * no current user, so such a resource may not use a behaviour that stamps one; it may instead declare the system
 * field `serviceClientId`, which records the oauth client id of the service that created the row.
 *
 *     'fields' => [
 *         'serviceClientId' => ['name' => 'serviceClientId', 'type' => 'varchar', 'length' => 80, 'system' => true],
 *     ],
 *     'acl' => [
 *         'service' => ['actions' => ['create'], 'kinds' => ['hermes'], 'fields' => ['name', 'slot']],
 *     ],
 *
 * apply() validates the opt-in when the metadata is loaded, so a resource that opts in with a user-stamping
 * behaviour, or with a `serviceClientId` field that is not a system field, fails fast.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Meta
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ServiceCreate
{
    /**
     * The field that records the creating service client, when a resource declares it. Named like the filter
     * placeholder (`ServiceAccess::CLIENT_PARAM`), so `{Model}.serviceClientId = :serviceClientId:` limits a service
     * to its own rows.
     *
     * @var string
     */
    public const CLIENT_FIELD = 'serviceClientId';

    /**
     * Behaviours that stamp the current user on a write, which a service request does not have.
     *
     * @var string[]
     */
    public const USER_STAMPING_BEHAVIORS = [
        'createdUserBehavior',
        'modifiedUserBehavior',
        'auditBehavior',
    ];

    /**
     * This function validates a model's service create opt-in and returns the metadata unchanged. Metadata that
     * does not open create to services is not checked.
     *
     * @param string $model Model name, for the error messages
     * @param array $metadata The model's metadata, as in app/metadata/model/{Model}.php
     * @return array
     * @throws \Gaia\Exception\Exception When the model may not open create to services
     */
    public static function apply($model, array $metadata)
    {
        if (!self::opensCreate($metadata)) {
            return $metadata;
        }

        $behaviors = isset($metadata['behaviors']) && is_array($metadata['behaviors']) ? $metadata['behaviors'] : [];
        $stamping = array_values(array_intersect(self::USER_STAMPING_BEHAVIORS, $behaviors));
        if ($stamping !== []) {
            self::fail($model, 'uses ' . implode(', ', $stamping) . ', which stamps the current user, and a service has none');
        }

        $field = $metadata['fields'][self::CLIENT_FIELD] ?? null;
        if ($field !== null && !Manager::isSystemFieldMeta($field)) {
            self::fail($model, "declares '" . self::CLIENT_FIELD . "' without 'system' => true, so a request could set it");
        }

        return $metadata;
    }

    /**
     * Whether any of the metadata's service rules lists create among its actions (D-078).
     *
     * @param array $metadata
     * @return bool
     */
    private static function opensCreate(array $metadata)
    {
        foreach (ServiceRules::of($metadata['acl']['service'] ?? null) as $rule) {
            $actions = $rule['actions'] ?? [];
            if (is_array($actions) && in_array('create', $actions, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string $model
     * @param string $problem
     * @return void
     * @throws \Gaia\Exception\Exception
     */
    private static function fail($model, $problem)
    {
        throw new \Gaia\Exception\Exception("Model {$model} opens create to services but {$problem}.");
    }
}
