<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Security;

use Gaia\Libraries\Meta\ServiceRules;

/**
 * Which resources a service token may reach, as the resources declare it in
 * their model ACL metadata (D-066). A resource opts in with:
 *
 * ```php
 * 'acl' => array(
 *     'service' => array(
 *         'actions' => array('get'),          // actions services may perform
 *         'kinds' => array('runtime'),        // service kinds (config/serviceclients.php)
 *         'filter' => 'Agent.delegable = 1',  // optional PHQL condition on the rows
 *         'fields' => array('rotateSecret'),  // fields services may write (create and update)
 *         'systemFields' => array('searchDesiredHash'), // system fields services may read
 *         'ignoreGroups' => true,             // its authorization groups need not be open to services
 *         'scopes' => array('update' => 'serviceclient.rotate'), // dedicated scope per action
 *     ),
 * ),
 * ```
 *
 * `service` may also be a list of such rules, one per service kind, each
 * with its own actions, filter, fields and scopes (D-078,
 * `Gaia\Libraries\Meta\ServiceRules`). Every question is answered by the
 * rule that names the calling client's kind.
 *
 * Nothing is reachable unless declared: a resource without `service`, an
 * action or kind not listed, or an action outside `ACTIONS` is denied.
 *
 * The filter may name the calling client with the bound placeholder
 * `:serviceClientId:` (`CLIENT_PARAM`), e.g. a service's own record. A write
 * action is open only with a filter, and only the listed `fields` may be
 * written (D-068). Create needs no filter, but the resource must not stamp
 * the current user, which a service lacks (checked when the metadata is
 * loaded, `Gaia\Libraries\Meta\ServiceCreate`); it too writes only the
 * listed `fields` (D-076). An action listed in `scopes` is granted only by a
 * token carrying exactly that scope word, not by a pattern of the action resource.
 *
 * System fields (D-071) stay hidden from services too, except those the
 * resource opens: `systemFields` for get, `fields` for update (a search
 * block opens its search columns to the ares service this way, D-072).
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Security
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ServiceAccess
{
    /**
     * Actions a resource may open to services. Delete is not among them. An
     * update must be limited by a filter, and a service request has no current
     * user while the write behaviours (createdUser, modifiedUser, audit) stamp
     * one: a resource that opens `update` performs the write itself (as
     * `ServiceclientController` rotates a secret), and one that opens `create`
     * may not use those behaviours at all (D-076).
     *
     * @var string[]
     */
    const ACTIONS = ['get', 'create', 'update'];

    /**
     * Actions that change existing rows, open only together with a filter.
     *
     * @var string[]
     */
    const WRITE_ACTIONS = ['update'];

    /**
     * Actions that write fields: a service may write only the listed `fields`.
     *
     * @var string[]
     */
    const FIELD_WRITE_ACTIONS = ['create', 'update'];

    /**
     * Name of the bound placeholder a filter uses for the calling client's id.
     */
    const CLIENT_PARAM = 'serviceClientId';

    /**
     * Resources that have no model of their own but read another model's
     * rows (`GET /agentspec/{agentId}` is the spec of an Agent). They follow
     * that model's opt-in, so the rule is declared once.
     *
     * @var string[]
     */
    const VIEWS = ['Agentspec' => 'Agent'];

    /**
     * Source of model metadata (`getModelMeta($modelName)`).
     *
     * @var object
     */
    protected $metaManager;

    /**
     * @param object $metaManager The metadata manager (`metaManager` service).
     */
    public function __construct($metaManager)
    {
        $this->metaManager = $metaManager;
    }

    /**
     * Whether a service of the kind may perform the action on the model.
     *
     * @param  string $modelName e.g. Agent
     * @param  string $action    e.g. get
     * @param  string $kind      The service client's kind, e.g. runtime
     * @return bool
     */
    public function allows($modelName, $action, $kind)
    {
        $rule = $this->rule($modelName, $kind);
        if ($rule === [] || !in_array($action, self::ACTIONS, true)) {
            return false;
        }

        if (in_array($action, self::WRITE_ACTIONS, true) && $this->recordFilter($modelName, $kind) === null) {
            return false;
        }

        return in_array($action, $this->stringList($rule, 'actions'), true);
    }

    /**
     * Whether a service of the kind may write the field (fields are closed unless listed).
     *
     * @param  string $modelName
     * @param  string $field
     * @param  string $kind
     * @return bool
     */
    public function allowsFieldWrite($modelName, $field, $kind)
    {
        return in_array((string) $field, $this->stringList($this->rule($modelName, $kind), 'fields'), true);
    }

    /**
     * Whether a service of the kind may perform the action on a system field
     * of the model: get on one listed in `systemFields`, update on one listed
     * in `fields`. Every other system field stays hidden (D-071, D-072).
     *
     * @param  string $modelName
     * @param  string $field
     * @param  string $action get|update
     * @param  string $kind
     * @return bool
     */
    public function opensSystemField($modelName, $field, $action, $kind)
    {
        $key = ['get' => 'systemFields', 'update' => 'fields'][$action] ?? null;
        if ($key === null || !$this->allows($modelName, $action, $kind)) {
            return false;
        }

        return in_array((string) $field, $this->stringList($this->rule($modelName, $kind), $key), true);
    }

    /**
     * Whether the resource opens its rows to services of the kind whatever
     * its authorization groups (an issue's project): the row filter alone
     * limits them (D-072). Otherwise every group must be open to the service (D-066).
     *
     * @param  string $modelName
     * @param  string $kind
     * @return bool
     */
    public function ignoresGroups($modelName, $kind)
    {
        return ($this->rule($modelName, $kind)['ignoreGroups'] ?? false) === true;
    }

    /**
     * The scope word that alone grants the action to the kind, if the resource names one.
     *
     * @param  string $modelName
     * @param  string $action
     * @param  string $kind
     * @return string|null
     */
    public function requiredScope($modelName, $action, $kind)
    {
        $rule = $this->rule($modelName, $kind);
        $scopes = isset($rule['scopes']) && is_array($rule['scopes']) ? $rule['scopes'] : [];
        $scope = $scopes[$action] ?? null;

        return is_string($scope) && trim($scope) !== '' ? $scope : null;
    }

    /**
     * The PHQL condition that limits the rows services of the kind see, if any.
     *
     * @param  string $modelName
     * @param  string $kind
     * @return string|null
     */
    public function recordFilter($modelName, $kind)
    {
        $rule = $this->rule($modelName, $kind);
        if (!isset($rule['filter']) || !is_string($rule['filter']) || trim($rule['filter']) === '') {
            return null;
        }

        return $rule['filter'];
    }

    /**
     * Whether the model declares the field that records the service client
     * creating a row (`serviceClientId`, D-076).
     *
     * @param  string $modelName
     * @return bool
     */
    public function recordsClient($modelName)
    {
        try {
            $metadata = $this->metaManager->getModelMeta(self::VIEWS[$modelName] ?? $modelName);
        } catch (\Throwable $e) {
            return false;
        }

        return isset($metadata['fields'][\Gaia\Libraries\Meta\ServiceCreate::CLIENT_FIELD]);
    }

    /**
     * The model's `acl.service` rule for the kind; empty when the model did
     * not open itself to the kind or is unknown.
     *
     * @param  string $modelName
     * @param  string $kind
     * @return array
     */
    protected function rule($modelName, $kind)
    {
        $modelName = self::VIEWS[$modelName] ?? $modelName;

        try {
            $metadata = $this->metaManager->getModelMeta($modelName);
        } catch (\Throwable $e) {
            return [];
        }

        return ServiceRules::forKind($metadata['acl']['service'] ?? null, $kind);
    }

    /**
     * A list of strings from the service metadata.
     *
     * @param  array  $service
     * @param  string $key
     * @return string[]
     */
    protected function stringList(array $service, $key)
    {
        $values = isset($service[$key]) && is_array($service[$key]) ? $service[$key] : [];
        return array_values(array_filter($values, 'is_string'));
    }
}
