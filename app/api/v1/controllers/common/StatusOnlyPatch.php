<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Common;

/**
 * For a resource whose PATCH only moves one record's status (a job's replay or cancel, a run's cancel): the body
 * carries the record's id, the same as the URL's, and its new status, and nothing else. A PATCH of the collection is
 * refused. The using controller authorizes the write and makes the change.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Foundation
 * @category Controller
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
trait StatusOnlyPatch
{
    /**
     * The PATCH body's attributes, checked: exactly `id` (the URL's) and `status`, a string.
     *
     * @return array {id, status}
     * @throws \Gaia\Exception\BadRequest
     */
    protected function statusPatch(): array
    {
        $attributes = $this->extractRequestAttributes();
        $id = isset($attributes['id']) ? (string) $attributes['id'] : '';
        if ($id === '' || (isset($this->id) && (string) $this->id !== $id)) {
            throw new \Gaia\Exception\BadRequest('The id of the record is required, the same as in the URL.');
        }
        if (array_diff(array_keys($attributes), ['id', 'status'])
            || !isset($attributes['status']) || !is_string($attributes['status'])) {
            throw new \Gaia\Exception\BadRequest('Only the status can be changed.');
        }
        $this->id = $id;

        return $attributes;
    }

    /**
     * Records are changed one at a time.
     *
     * @throws \Gaia\Exception\BadRequest
     */
    public function patchCollectionAction()
    {
        throw new \Gaia\Exception\BadRequest('The id of the record is required, the same as in the URL.');
    }
}
