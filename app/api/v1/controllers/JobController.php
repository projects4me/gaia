<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;
use Gaia\Libraries\Runtime\JobRedactor;
use Gaia\Libraries\Runtime\JobTransitionRefused;
use Gaia\Libraries\Runtime\JobTransitions;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\MVC\REST\Controllers\Common\StatusOnlyPatch;

/**
 * Job Controller (Runtime D-008)
 *
 * The durable runtime's jobs, for system administrators: the standard GET lists them (filter by `status`, `lane`,
 * `kind` or `runId`; include `attempts`) and reads one. Jobs are queued by Gaia itself, so there is no POST or DELETE.
 * A PATCH only moves one job's status, through JobTransitions: `queued` replays a dead job, `cancelled` cancels a
 * queued or leased one; any other change is a 400 and a job whose status does not allow it a 409. Every response has
 * the secrets of its jobs and attempts masked (JobRedactor).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Foundation
 * @category Controller
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JobController extends RestController
{
    use StatusOnlyPatch;

    /**
     * Replay or cancel the job, then answer with it.
     *
     * @return \Phalcon\Http\Response
     * @throws \Gaia\Exception\BadRequest
     * @throws \Gaia\Exception\Conflict
     * @throws \Gaia\Exception\ResourceNotFound
     */
    public function patchAction()
    {
        $attributes = $this->authorizeRecordUpdate($this->statusPatch());
        if (!\Gaia\MVC\Models\Job::findFirst(['conditions' => 'id = :id:', 'bind' => ['id' => $this->id]])) {
            throw new \Gaia\Exception\ResourceNotFound('The job was not found.');
        }

        $db = $this->getDI()->getShared('db');
        try {
            (new JobTransitions(new PostgresJobQueue($db, RuntimeConfig::fromSettings())))
                ->apply($this->id, (string) $attributes['status']);
        } catch (\InvalidArgumentException $e) {
            throw new \Gaia\Exception\BadRequest($e->getMessage());
        } catch (JobTransitionRefused $e) {
            throw new \Gaia\Exception\Conflict($e->getMessage());
        }

        return $this->getAction();
    }

    /**
     * {@inheritdoc}
     */
    protected function returnResponse(array $data)
    {
        return parent::returnResponse((new JobRedactor())->document($data));
    }
}
