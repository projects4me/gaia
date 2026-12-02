<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components\Collab;

use Phalcon\Events\Event;

/**
 * This component tells the collab server when a doc is locked, unlocked or
 * deleted. Single-record writes are committed when the event fires. A
 * collection patch fires it inside an open transaction, so those
 * notifications wait until the request ends and are sent only if the doc
 * still has the state the write gave it.
 *
 * @class   DocAccessComponent
 * @package Gaia\MVC\REST\Controllers\Components\Collab
 */
class DocAccessComponent
{
    /**
     * @var  CollabNotifier
     * @type CollabNotifier
     */
    protected $notifier;

    /**
     * Notifications waiting for the end of the request: docId => reason.
     *
     * @var  array
     * @type array
     */
    protected $pending = array();

    /**
     * @param  CollabNotifier|null $notifier Notifier used to call the collab server.
     * @method __construct
     * @return void
     */
    public function __construct($notifier = null)
    {
        $this->notifier = $notifier ?: new CollabNotifier();
    }

    /**
     * Sends locked or unlocked when the lock changed.
     *
     * @param  Event $event      The event object.
     * @param  mixed $controller The controller that fired the event.
     * @param  mixed $model      The persisted doc.
     * @method afterUpdate
     * @return void
     */
    public function afterUpdate(Event $event, $controller, $model)
    {
        if (empty($model->audit) || !is_array($model->audit) || !isset($model->audit['locked'])
            || !is_array($model->audit['locked']) || !array_key_exists('new', $model->audit['locked'])) {
            return;
        }
        $change = $model->audit['locked'];
        $locked = filter_var($change['new'], FILTER_VALIDATE_BOOLEAN);
        if (array_key_exists('old', $change) && filter_var($change['old'], FILTER_VALIDATE_BOOLEAN) === $locked) {
            return;
        }

        $this->send($controller, $model, $locked ? CollabNotifier::REASON_LOCKED : CollabNotifier::REASON_UNLOCKED);
    }

    /**
     * Sends deleted after a successful delete.
     *
     * @param  Event $event      The event object.
     * @param  mixed $controller The controller that fired the event.
     * @param  mixed $model      The deleted doc.
     * @method afterDelete
     * @return void
     */
    public function afterDelete(Event $event, $controller, $model)
    {
        $this->send($controller, $model, CollabNotifier::REASON_DELETED);
    }

    /**
     * Sends now, or queues when the write is part of a collection patch.
     *
     * @param  mixed  $controller The controller that fired the event.
     * @param  mixed  $model      The doc.
     * @param  string $reason     The access reason.
     * @method send
     * @return void
     */
    protected function send($controller, $model, $reason)
    {
        if (!$this->notifier->isEnabled() || empty($model->id)) {
            return;
        }
        $id = (string) $model->id;

        if ($this->inTransaction($controller)) {
            if (empty($this->pending)) {
                register_shutdown_function(array($this, 'flush'));
            }
            $this->pending[$id] = $reason;
            return;
        }

        $this->notifier->notifyAccessChanged($id, $reason);
    }

    /**
     * Whether the write runs inside the collection patch transaction.
     *
     * @param  mixed $controller The controller that fired the event.
     * @method inTransaction
     * @return bool
     */
    protected function inTransaction($controller)
    {
        return is_object($controller) && isset($controller->dispatcher)
            && $controller->dispatcher->getActionName() === 'patchCollection';
    }

    /**
     * Sends the queued notifications whose state is still current, so a
     * rolled-back write sends nothing.
     *
     * @method flush
     * @return void
     */
    public function flush()
    {
        $pending = $this->pending;
        $this->pending = array();
        foreach ($pending as $id => $reason) {
            try {
                if ($this->stillCurrent($id, $reason)) {
                    $this->notifier->notifyAccessChanged($id, $reason);
                }
            } catch (\Throwable $e) {
                // fail open, but leave a trace
                global $logger;
                if ($logger) {
                    $logger->error('Collab flush failed: doc=' . $id . ' ' . $e->getMessage());
                }
            }
        }
    }

    /**
     * Whether the committed doc still matches the queued reason.
     *
     * @param  string $id     The doc id.
     * @param  string $reason The queued reason.
     * @method stillCurrent
     * @return bool
     */
    protected function stillCurrent($id, $reason)
    {
        $doc = \Gaia\MVC\Models\Doc::findFirst(array(
            'conditions' => 'id = :id:',
            'bind' => array('id' => $id),
        ));
        if ($reason === CollabNotifier::REASON_DELETED) {
            return !$doc || !empty($doc->deleted);
        }
        return $doc && !empty($doc->locked) === ($reason === CollabNotifier::REASON_LOCKED);
    }
}
