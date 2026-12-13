<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components\Events;

use Gaia\Libraries\Runtime\EventOrigin;
use Gaia\Libraries\Runtime\OutboxWriter;
use Gaia\Libraries\Workflows\TriggerEventCatalog;
use Gaia\Libraries\Workflows\WorkflowChangeEvents;

/**
 * Writes the trigger events of the records a workflow run created or changed
 * to the outbox (PP-001), with the run as their origin, so the dispatcher
 * starts the runs they trigger as runs of their own, with the chain and depth
 * LoopGuard checks, instead of nesting them in the run's call stack.
 *
 * The rows join the caller's transaction (a step job's): they commit with the
 * step's change or roll back with it. A caller with no open transaction (the
 * inline runner) gets one per record, so the record's events commit together.
 * A failure throws: the step job retries, the inline runner logs it.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\MVC\REST\Controllers\Components\Events
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowChangeOutbox implements WorkflowChangeEvents
{
    /**
     * @var OutboxWriter|null Built on first use.
     */
    private $outbox;

    /**
     * @var WorkflowTriggerPayloads
     */
    private $payloads;

    /**
     * @param OutboxWriter|null            $outbox
     * @param WorkflowTriggerPayloads|null $payloads
     */
    public function __construct(?OutboxWriter $outbox = null, ?WorkflowTriggerPayloads $payloads = null)
    {
        $this->outbox = $outbox;
        $this->payloads = $payloads ?: new WorkflowTriggerPayloads();
    }

    /**
     * {@inheritdoc}
     */
    public function changed($record, $on, EventOrigin $origin)
    {
        $audit = isset($record->audit) && is_array($record->audit) ? $record->audit : [];
        if ($on !== TriggerEventCatalog::ON_CREATE && !$audit) {
            return;
        }
        $events = $this->payloads->of($record, $on, $on === TriggerEventCatalog::ON_CREATE ? [] : $audit);
        if ($events === []) {
            return;
        }

        $db = \Phalcon\Di\Di::getDefault()->getShared('db');
        $own = !$db->isUnderTransaction();
        if ($own) {
            $db->begin();
        }
        try {
            foreach ($events as $payload) {
                $this->outbox()->append((string) $payload['eventName'], $record, $payload, $origin);
            }
            if ($own) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($own) {
                $db->rollback();
            }
            throw $e;
        }
    }

    /**
     * @return OutboxWriter
     */
    private function outbox()
    {
        if ($this->outbox === null) {
            $this->outbox = new OutboxWriter();
        }

        return $this->outbox;
    }
}
