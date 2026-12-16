<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Exception\Access;
use Gaia\Libraries\Limits\LimitCatalog;
use Gaia\Libraries\Limits\LimitDefinition;
use Gaia\Libraries\Limits\LimitOverrides;
use Gaia\Libraries\Limits\LimitOverrideValidator;
use Gaia\Libraries\Workspaces\WorkspaceAdmin;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * The `limits` override of a connection, workflow or workspace (Limits D-002): a JSON object of catalog keys the
 * model's layer may set, each a number within the key's range (422 naming the key), stored normalised (keys sorted,
 * null when empty). Setting or changing it needs `workspace.update` (403), on top of the record's own update
 * permission; a save that leaves it as it was passes.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class limitsBehavior extends Behavior implements BehaviorInterface
{
    public const NOT_ALLOWED = 'Only a workspace admin may change limits.';

    /**
     * The layer each model's override is, by model class short name.
     */
    public const LAYERS = [
        'Integrationconnection' => LimitDefinition::LAYER_CONNECTION,
        'Workflow' => LimitDefinition::LAYER_WORKFLOW,
        'Workspace' => LimitDefinition::LAYER_WORKSPACE,
    ];

    /**
     * @var LimitOverrideValidator|null
     */
    private $validator;

    /**
     * @param LimitOverrideValidator|null $validator Injected in tests; defaults to the configured catalog.
     */
    public function __construct(?LimitOverrideValidator $validator = null)
    {
        $this->validator = $validator;
    }

    /**
     * Returning false from a before* event cancels the save.
     *
     * @param  string         $eventType
     * @param  ModelInterface $model
     * @return mixed
     */
    public function notify($eventType, ModelInterface $model)
    {
        if (method_exists($this, $eventType)) {
            return $this->$eventType($model);
        }
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     * @throws Access
     */
    protected function beforeValidationOnCreate($model)
    {
        return $this->check($model, null);
    }

    /**
     * A soft delete leaves the field alone. An unchanged override is not validated again, so a key the catalog later
     * drops or tightens doesn't block saving the record's other fields.
     *
     * @param  ModelInterface $model
     * @return bool
     * @throws Access
     */
    protected function beforeValidationOnUpdate($model)
    {
        if (!empty($model->isDeleting)) {
            return true;
        }
        $snapshot = $model->getSnapshotData();
        $stored = is_array($snapshot) && array_key_exists('limits', $snapshot) ? $snapshot['limits'] : null;

        return $this->check($model, LimitOverrides::read($stored));
    }

    /**
     * @param  ModelInterface $model
     * @param  array|null     $stored The override saved before this request; null on create
     * @return bool
     * @throws Access
     */
    private function check($model, ?array $stored)
    {
        $raw = $model->readAttribute('limits');
        $incoming = LimitOverrides::parse($raw);
        if ($stored !== null && $incoming !== null
            && LimitOverrides::encode($incoming) === LimitOverrides::encode($stored)) {
            $model->writeAttribute('limits', LimitOverrides::encode($incoming));
            return true;
        }

        $problem = $this->validator()->problem($this->layerOf($model), $raw);
        if ($problem !== null) {
            $model->appendMessage(new Message($problem, 'limits', 'InvalidValue'));
            return false;
        }

        $overrides = LimitOverrides::read($raw);
        $changed = LimitOverrides::encode($overrides) !== LimitOverrides::encode($stored ?? []);
        if ($changed && !$this->mayChange()) {
            throw new Access(self::NOT_ALLOWED);
        }
        $model->writeAttribute('limits', LimitOverrides::encode($overrides));

        return true;
    }

    /**
     * @param  ModelInterface $model
     * @return string
     */
    protected function layerOf($model)
    {
        $class = get_class($model);
        $short = substr($class, (int) strrpos('\\' . $class, '\\'));
        if (!isset(self::LAYERS[$short])) {
            throw new \LogicException("limitsBehavior is not set up for {$class}.");
        }

        return self::LAYERS[$short];
    }

    /**
     * Whether the caller may change limits.
     *
     * @return bool
     */
    protected function mayChange()
    {
        return WorkspaceAdmin::isCaller();
    }

    /**
     * @return LimitOverrideValidator
     */
    private function validator()
    {
        if ($this->validator === null) {
            $this->validator = new LimitOverrideValidator(LimitCatalog::fromConfig());
        }

        return $this->validator;
    }
}
