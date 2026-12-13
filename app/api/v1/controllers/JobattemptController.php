<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;
use Gaia\Libraries\Runtime\JobRedactor;

/**
 * Jobattempt Controller (Runtime D-008)
 *
 * The attempts of the durable runtime's jobs, for system administrators: read only (the route allows GET alone),
 * filter by `jobId`. The queue writes them. Every response has the secrets in their errors masked (JobRedactor).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Foundation
 * @category Controller
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JobattemptController extends RestController
{
    /**
     * {@inheritdoc}
     */
    protected function returnResponse(array $data)
    {
        return parent::returnResponse((new JobRedactor())->document($data));
    }
}
