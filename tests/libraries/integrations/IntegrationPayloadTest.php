<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\IntegrationPayload;
use Gaia\Libraries\Integrations\MilestonePayloadBuilder;
use PHPUnit\Framework\TestCase;

/**
 * The integration view of an event payload (Integrations D-002): attached at
 * event time, read by integration flows only.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Tests\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IntegrationPayloadTest extends TestCase
{
    /**
     * @return array A milestone.completed payload in TriggerPayload's shape, with a column off the allowlist.
     */
    private function milestoneCompleted(): array
    {
        return [
            'schemaVersion' => 1,
            'eventId' => 'e-1',
            'eventName' => 'milestone.completed',
            'occurredAt' => '2026-12-15T10:00:00Z',
            'projectId' => 'p-1',
            'resource' => ['type' => 'milestone', 'id' => 'm-1'],
            'actorId' => 'u-1',
            'meta' => ['actorName' => 'Admin'],
            'actor' => ['id' => 'u-1', 'name' => 'Admin'],
            'milestone' => ['id' => 'm-1', 'name' => 'v1', 'status' => 'completed', 'newColumn' => 'x'],
            'changes' => [
                'status' => ['before' => 'open', 'after' => 'completed'],
                'newColumn' => ['before' => null, 'after' => 'x'],
            ],
        ];
    }

    /**
     * @return array
     */
    private function attached(): array
    {
        $payload = $this->milestoneCompleted();

        return (new IntegrationPayload())->attach($payload, 'milestone.completed', 'Milestone', $payload['milestone']);
    }

    /**
     * An event with a builder keeps today's payload and gains the integration view.
     *
     * @return void
     */
    public function testAttachAddsTheViewNextToTodaysPayload()
    {
        $attached = $this->attached();

        $expected = $this->milestoneCompleted();
        $this->assertSame($expected, array_diff_key($attached, [IntegrationPayload::KEY => true]));
        $resource = $attached[IntegrationPayload::KEY]['resource'];
        $this->assertSame(array_merge(['schemaVersion'], MilestonePayloadBuilder::FIELDS), array_keys($resource));
        $this->assertSame('completed', $resource['status']);
        $this->assertSame(
            ['status' => ['before' => 'open', 'after' => 'completed']],
            $attached[IntegrationPayload::KEY]['changes']
        );
    }

    /**
     * An event without a builder is left as it is.
     *
     * @return void
     */
    public function testAttachLeavesAnEventWithoutABuilder()
    {
        $payload = ['eventName' => 'comment.added', 'comment' => ['id' => 'c-1']];

        $this->assertSame($payload, (new IntegrationPayload())->attach($payload, 'comment.added', 'Comment', ['id' => 'c-1']));
    }

    /**
     * Acceptance: an integration flow sees the envelope, the allowlisted fields plus schemaVersion, and the
     * allowlisted changes; never the full record.
     *
     * @return void
     */
    public function testAnIntegrationFlowReadsTheView()
    {
        $attached = $this->attached();
        $attached['workflowRun'] = ['chain' => 'c-1'];

        $inputs = (new IntegrationPayload())->inputsFor($attached, true, ['workflowRun']);

        $this->assertSame(
            ['eventId', 'eventName', 'occurredAt', 'projectId', 'actor', 'workflowRun', 'resource', 'changes'],
            array_keys($inputs)
        );
        $this->assertSame($attached[IntegrationPayload::KEY]['resource'], $inputs['resource']);
        $this->assertSame($attached[IntegrationPayload::KEY]['changes'], $inputs['changes']);
        $this->assertArrayNotHasKey('newColumn', $inputs['resource']);
    }

    /**
     * A business workflow, or a workflow stored without a kind, reads today's payload without the view.
     *
     * @return void
     */
    public function testABusinessWorkflowReadsTodaysPayload()
    {
        $integration = new IntegrationPayload();

        $this->assertSame($this->milestoneCompleted(), $integration->inputsFor($this->attached(), false));
    }

    /**
     * An integration flow on an event without a view gets the envelope only: never the full record.
     *
     * @return void
     */
    public function testAnIntegrationFlowOnAnEventWithoutAViewGetsTheEnvelopeOnly()
    {
        $payload = $this->milestoneCompleted();

        $inputs = (new IntegrationPayload())->inputsFor($payload, true);

        $this->assertSame(
            ['eventId', 'eventName', 'occurredAt', 'projectId', 'actor', 'resource', 'changes'],
            array_keys($inputs)
        );
        $this->assertNull($inputs['resource']);
        $this->assertSame([], $inputs['changes']);
    }
}
