<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Exception\Access;
use Gaia\Exception\ResourceNotFound;

/**
 * Checks a record write against the request's ACL (the `acl` service): the
 * model's update permission, each field's, and the record's scope, as a
 * PATCH of the record would. The ACL is given by the caller; without one
 * every write is refused, so a wiring fault never becomes an unchecked write.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AclRecordWriteGuard implements RecordWriteGuard
{
    /**
     * @var object|null The request's Acl or ServiceAcl.
     */
    private $acl;

    /**
     * @param object|null $acl
     */
    public function __construct($acl)
    {
        $this->acl = $acl;
    }

    /**
     * {@inheritdoc}
     */
    public function assertMayUpdate($model, $id, array $values)
    {
        $acl = $this->acl;
        if ($acl === null) {
            throw new ActorStepRefusal("There is no access check for {$model} here, so it cannot be changed.", 403);
        }
        try {
            $acl->checkModelAccess($model, 'update');
            foreach (array_keys($values) as $field) {
                if (!$acl->isFieldActionAllowed($model, $field, 'update')) {
                    throw new ActorStepRefusal("You may not change {$model}.{$field}.", 403);
                }
            }
            $acl->assertWriteInScope($model, $values + ['id' => $id], $id);
            $acl->assertSystemRecordWrite($model, $values, $id);
        } catch (Access $e) {
            throw new ActorStepRefusal("You may not change this {$model}.", 403);
        } catch (ResourceNotFound $e) {
            throw new ActorStepRefusal("{$model} {$id} does not exist.", 404);
        }
    }
}
