<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components;

use Gaia\Libraries\Utils\Util;
use Phalcon\Events\Event;

/**
 * Hands a publish's `confirmLoad: true` (Workflows D-001, PP-018 §6.3) to the model being saved, as `confirmLoad`
 * (not a column), so the publish goes ahead when its projected load is near the capacity limit. The flag is read from
 * the request body's `data.attributes` (or a flat body) of `POST /workflowversion` and `PATCH /workflow/{id}`, and
 * from the resource with the model's id in a collection PATCH (`PATCH /workflow {collection}`).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\MVC\REST\Controllers\Components
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LoadConfirmationComponent
{
    /**
     * @param  Event $event
     * @param  mixed $controller
     * @param  mixed $model The model about to be created
     * @return void
     */
    public function beforeCreate(Event $event, $controller, $model)
    {
        $model->confirmLoad = $this->confirmed($controller);
    }

    /**
     * @param  Event $event
     * @param  mixed $controller
     * @param  mixed $model The model about to be updated
     * @return void
     */
    public function beforeUpdate(Event $event, $controller, $model)
    {
        $model->confirmLoad = $this->confirmed($controller, isset($model->id) ? (string) $model->id : null);
    }

    /**
     * Whether the request body says `confirmLoad: true`: in a collection PATCH, on the resource with the model's id.
     *
     * @param  mixed       $controller
     * @param  string|null $id The id of the model being updated
     * @return bool
     */
    private function confirmed($controller, ?string $id = null): bool
    {
        $body = (new Util())->objectToArray($controller->request->getJsonRawBody());
        if (!is_array($body)) {
            return false;
        }
        if (isset($body['collection']) && is_array($body['collection'])) {
            foreach ($body['collection'] as $resource) {
                if (is_array($resource) && isset($resource['id']) && (string) $resource['id'] === $id) {
                    return ($resource['confirmLoad'] ?? null) === true;
                }
            }

            return false;
        }
        $attributes = isset($body['data']['attributes']) && is_array($body['data']['attributes'])
            ? $body['data']['attributes']
            : $body;

        return ($attributes['confirmLoad'] ?? null) === true;
    }
}
