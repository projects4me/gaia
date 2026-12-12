<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Libraries\Docs\DocLinkRules;
use Gaia\Libraries\Docs\DocLinks;
use Gaia\Libraries\Utils\AdvisoryLock;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * Guards a doc link (Docs D-018). On create it locks the source doc's links,
 * checks {@see DocLinkRules} and sets projectId and targetProjectId from the
 * two docs, whatever the request sent. On update the type and the docs
 * cannot change and the project ids keep their stored values. The save must
 * run in a transaction (see Doclink::save).
 *
 * @author Hammad Hassan <gollomer@gmail.com>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class docLinkBehavior extends Behavior implements BehaviorInterface
{
    const IMMUTABLE = 'A link\'s type and docs can\'t be changed: delete the link and create a new one.';

    const IMMUTABLE_FIELDS = ['sourceDocId', 'targetDocId', 'type'];

    const DERIVED_FIELDS = ['projectId', 'targetProjectId'];

    const LOCK_PREFIX = 'doclinks:';

    /**
     * @var DocLinkRules|null
     */
    private $rules;

    /**
     * @var AdvisoryLock|null
     */
    private $lock;

    /**
     * @param array             $options
     * @param DocLinkRules|null $rules
     * @param AdvisoryLock|null $lock
     */
    public function __construct(array $options = [], $rules = null, $lock = null)
    {
        parent::__construct($options);
        $this->rules = $rules;
        $this->lock = $lock;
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
     */
    protected function beforeValidationOnCreate($model)
    {
        $source = (string) $model->readAttribute('sourceDocId');
        $target = (string) $model->readAttribute('targetDocId');
        $type = (string) $model->readAttribute('type');
        if ($source === '' || $target === '' || $type === '') {
            // Required-field validation reports the missing value.
            return true;
        }

        // Two concurrent creates of the same link both pass the duplicate
        // check unless they are serialised on the source doc.
        $this->lock($model)->lock(self::LOCK_PREFIX . $source);
        $result = $this->rules()->check($source, $target, $type);
        if ($result['error'] !== null) {
            $model->appendMessage(new Message($result['error'], $result['field'], 'InvalidValue'));
            return false;
        }

        $model->writeAttribute('projectId', $result['projectId']);
        $model->writeAttribute('targetProjectId', $result['targetProjectId']);

        return true;
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    protected function beforeValidationOnUpdate($model)
    {
        $snapshot = $model->getSnapshotData();
        if (!is_array($snapshot) || $snapshot === []) {
            return true;
        }

        foreach (self::IMMUTABLE_FIELDS as $field) {
            if ((string) ($snapshot[$field] ?? '') !== (string) $model->readAttribute($field)) {
                $model->appendMessage(new Message(self::IMMUTABLE, $field, 'InvalidValue'));
                return false;
            }
        }
        foreach (self::DERIVED_FIELDS as $field) {
            if (array_key_exists($field, $snapshot)) {
                $model->writeAttribute($field, $snapshot[$field]);
            }
        }

        return true;
    }

    /**
     * @return DocLinkRules
     */
    private function rules()
    {
        if ($this->rules === null) {
            $this->rules = new DocLinkRules(new DocLinks());
        }

        return $this->rules;
    }

    /**
     * The lock is on the connection the link saves through, so it is held
     * until the save's transaction ends.
     *
     * @param  ModelInterface $model
     * @return AdvisoryLock
     */
    private function lock($model)
    {
        if ($this->lock !== null) {
            return $this->lock;
        }

        return new AdvisoryLock($model->getWriteConnection());
    }
}
