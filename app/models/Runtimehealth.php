<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models;

use Gaia\Core\MVC\Models\Model;
use Gaia\Libraries\Runtime\RuntimeHealthReports;
use Phalcon\Messages\Message;

/**
 * Runtime health Model (Runtime D-020): the latest machine health report of a runtime.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Model
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class Runtimehealth extends Model
{
    /**
     * Record the report. A create never inserts a row per report: once runtimehealthBehavior has checked it,
     * RuntimeHealthReports upserts the calling runtime's one row in a single statement. The record then carries
     * the id of that row, which the response reads back.
     *
     * @return bool false when the report is refused (the messages say why)
     */
    public function save(): bool
    {
        if ($this->fireEventCancel('beforeValidationOnCreate') === false) {
            return false;
        }

        $newId = (string) ($this->newId ?? $this->id);
        if ($newId === '') {
            throw new \LogicException('A runtime health report needs an id for its first row.');
        }

        $reports = new RuntimeHealthReports($this->getDI()->get('db'));
        try {
            $id = $reports->record(
                $newId,
                (string) $this->serviceClientId,
                (bool) $this->dockerHealthy,
                (float) $this->load1,
                (int) $this->cpuCount,
                (float) $this->memAvailablePercent,
                (string) $this->runningSuites,
                (bool) $this->gaiaReachable
            );
        } catch (\RuntimeException $e) {
            $this->appendMessage(new Message($e->getMessage(), 'serviceClientId', 'NotALiveClient'));

            return false;
        }
        $this->id = $id;
        $this->newId = $id;

        return true;
    }
}
