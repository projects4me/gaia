<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\DryRunRefusal;
use Gaia\Libraries\Workflows\DryRunSample;
use Gaia\Libraries\Workflows\RecordEventEnvelopes;
use Gaia\Libraries\Workflows\TestRunPayload;
use PHPUnit\Framework\TestCase;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Database test for DryRunSample: an outbox event's payload as a run would read it, and the refusals for a missing
 * event or a trigger that does not start on it. The outbox row is written in a transaction rolled back after the test.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DryRunSampleTest extends TestCase
{
    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

    /**
     * @var DryRunSample
     */
    private $sample;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->getShared('db');
        $this->db->begin();
        $envelopes = $this->createMock(RecordEventEnvelopes::class);
        $this->sample = new DryRunSample(new TestRunPayload($envelopes), $this->db);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        while ($this->db->isUnderTransaction()) {
            $this->db->rollback();
        }
    }

    public function testAnOutboxEventGivesItsPayloadWithItsNameIdAndProject()
    {
        $eventId = create_guid();
        $this->db->execute(
            'INSERT INTO outbox (id, "eventId", "eventName", "workspaceId", "projectId", "resourceType", "resourceId",'
            . ' payload, origin, traceparent, "createdAt", "dispatchedAt") VALUES (?, ?, ?, NULL, ?, ?, ?, ?, ?, NULL, ?, NULL)',
            [
                create_guid(), $eventId, 'issue.modified', 'project-1', 'Issue', 'issue-1',
                json_encode(['resource' => ['type' => 'issue', 'id' => 'issue-1']]),
                json_encode(['type' => 'person', 'id' => 'user-1']),
                '2026-12-15 10:00:00',
            ]
        );

        $payload = $this->sample->outboxEvent(['kind' => 'issue.modified', 'config' => []], $eventId);

        $this->assertSame([
            'resource' => ['type' => 'issue', 'id' => 'issue-1'],
            'eventName' => 'issue.modified',
            'eventId' => $eventId,
            'projectId' => 'project-1',
        ], $payload);

        try {
            $this->sample->outboxEvent(['kind' => 'comment.added', 'config' => []], $eventId);
            $this->fail('A trigger of another event was not refused.');
        } catch (DryRunRefusal $e) {
            $this->assertSame(422, $e->getCode());
        }
    }

    public function testAMissingEventIsRefused()
    {
        $this->expectException(DryRunRefusal::class);
        $this->expectExceptionCode(404);

        $this->sample->outboxEvent(['kind' => 'issue.modified', 'config' => []], create_guid());
    }
}
