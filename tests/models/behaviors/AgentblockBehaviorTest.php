<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Libraries\Agents\Blocks\AgentBlockReferences;
use Gaia\Libraries\Agents\Blocks\AgentEvents;
use Gaia\Libraries\Agents\Blocks\AgentBlockRetries;
use Gaia\Libraries\Agents\Blocks\BlockClassifier;
use Gaia\Libraries\Agents\Blocks\BlockRetryPolicy;
use Gaia\Libraries\Agents\Blocks\BlockRetryTimes;
use Gaia\Libraries\Agents\RuntimeAgents;
use Gaia\MVC\Models\Behaviors\agentblockBehavior;
use PHPUnit\Framework\TestCase;

/**
 * Tests agentblockBehavior (Agent runtime D-001): a runtime's report is checked and completed, a change keeps what
 * identifies the block, status moves follow the lifecycle and each move writes its event.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Models\Behaviors
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentblockBehaviorTest extends TestCase
{
    use WorkflowModelStub;

    /**
     * Events the behaviour recorded: [kind, agentId, note].
     *
     * @var array
     */
    private $events = [];

    /**
     * The ids of the blocks whose retry timer the behaviour queued.
     *
     * @var string[]
     */
    private $queued = [];

    public function testAReportIsCompletedFromTheIssueAndSignature()
    {
        $model = $this->model($this->report(['class' => 'broken', 'status' => 'resolved', 'retryCount' => 9]));

        $this->assertTrue($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame('project-1', $model->projectId);
        $this->assertSame('db down', $model->signature);
        $this->assertSame(hash('sha256', 'db down'), $model->signatureHash);
        $this->assertSame('broken', $model->class);
        $this->assertSame('open', $model->status);
        $this->assertSame(0, $model->retryCount);
        $this->assertSame($model->firstBlockedAt, $model->lastBlockedAt);
        $this->assertNull($model->nextRetryAt);
    }

    public function testAReportWithoutAClassIsClassified()
    {
        $model = $this->model($this->report(['class' => '', 'detail' => "npm ci\nCannot connect to the Docker daemon at unix:///var/run/docker.sock"]));
        $this->assertTrue($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame('service_down', $model->class);

        $model = $this->model($this->report(['reason' => 'base_test_failed', 'detail' => 'out of memory']));
        $this->assertTrue($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame('broken', $model->class);

        $model = $this->model($this->report());
        $this->assertTrue($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame('other', $model->class);
    }

    public function testAClassThatIsNotABlockClassIsRefused()
    {
        $model = $this->model($this->report(['class' => 'flaky']));
        $this->assertFalse($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame(['class must be one of contention, service_down, broken, other.'], $model->messages);

        $model = $this->model($this->stored(['class' => 'flaky']), $this->stored());
        $this->assertFalse($this->behavior()->notify('beforeValidationOnUpdate', $model));
        $this->assertSame(['class must be one of contention, service_down, broken, other.'], $model->messages);
    }

    public function testTheSameFailureFromAnotherCheckoutHasTheSameSignature()
    {
        $first = $this->model($this->report([
            'signature' => 'PHP Fatal error: Uncaught Error in /home/a/.runs/issue-12/gaia/core/libs/Foo.php:41',
        ]));
        $second = $this->model($this->report([
            'signature' => 'PHP Fatal error: Uncaught Error in /home/b/.runs/issue-98/gaia/core/libs/Foo.php:57',
        ]));

        $this->assertTrue($this->behavior()->notify('beforeValidationOnCreate', $first));
        $this->assertTrue($this->behavior()->notify('beforeValidationOnCreate', $second));
        $this->assertSame('PHP Fatal error: Uncaught Error in <path>/Foo.php:<n>', $first->signature);
        $this->assertSame($first->signature, $second->signature);
        $this->assertSame($first->signatureHash, $second->signatureHash);
        $this->assertSame(hash('sha256', $first->signature), $first->signatureHash);
    }

    public function testWithoutASignatureItIsTakenFromTheDetail()
    {
        $model = $this->model($this->report(['signature' => null, 'detail' => "running suite\nError: tree changed at 12:01:33"]));

        $this->assertTrue($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame('Error: tree changed at <time>', $model->signature);
        $this->assertSame('contention', $model->class);
    }

    public function testAReportNeedsARuntimeThatServesTheAgent()
    {
        $model = $this->model($this->report(['serviceClientId' => '']));
        $this->assertFalse($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame(['Only a runtime reports an agent block.'], $model->messages);

        $model = $this->model($this->report(['agentId' => 'agent-elsewhere']));
        $this->assertFalse($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame(['agentId must be an agent this runtime serves.'], $model->messages);
    }

    public function testAReportNeedsAnIssueAStepAndASignature()
    {
        $model = $this->model($this->report(['issueId' => 'missing']));
        $this->assertFalse($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame(['issueId must be an existing issue.'], $model->messages);

        $model = $this->model($this->report(['step' => 'lunch']));
        $this->assertFalse($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertStringStartsWith('step must be one of', $model->messages[0]);

        $model = $this->model($this->report(['signature' => '  ']));
        $this->assertFalse($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame(['signature is required.'], $model->messages);

        $model = $this->model($this->report(['blockerIssueId' => 'missing']));
        $this->assertFalse($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame(['blockerIssueId must be an existing issue.'], $model->messages);
    }

    public function testAChangeCannotAlterWhatIdentifiesTheBlock()
    {
        $model = $this->model($this->stored(['signature' => 'other']), $this->stored());

        $this->assertFalse($this->behavior()->notify('beforeValidationOnUpdate', $model));
        $this->assertSame(['signature of an agent block cannot be changed.'], $model->messages);
    }

    public function testRetryingCountsARetryAndWritesARetriedEvent()
    {
        $behavior = $this->behavior();
        $model = $this->model($this->stored(['status' => 'retrying']), $this->stored());

        $this->assertTrue($behavior->notify('beforeValidationOnUpdate', $model));
        $behavior->notify('afterUpdate', $model);
        $this->assertSame(2, $model->retryCount);
        $this->assertSame([['retried', 'agent-1', 'flaky']], $this->events);
    }

    public function testRetryDueStartsTheRetry()
    {
        $behavior = $this->behavior();
        $model = $this->model($this->stored(['status' => 'retry_due']), $this->stored());

        $this->assertTrue($behavior->notify('beforeValidationOnUpdate', $model));
        $behavior->notify('afterUpdate', $model);
        $this->assertSame(2, $model->retryCount);
        $this->assertSame([['retried', 'agent-1', 'flaky']], $this->events);
        $this->assertSame([], $this->queued);
    }

    public function testTheRuntimeTakingUpADueRetryIsTheSameRetry()
    {
        $behavior = $this->behavior();
        $model = $this->model($this->stored(['status' => 'retrying']), $this->stored(['status' => 'retry_due']));

        $this->assertTrue($behavior->notify('beforeValidationOnUpdate', $model));
        $behavior->notify('afterUpdate', $model);
        $this->assertSame(1, $model->retryCount);
        $this->assertSame([], $this->events);
    }

    public function testAReportPlansItsRetryAndQueuesItsTimer()
    {
        $behavior = $this->behavior();
        $model = $this->model($this->report(['class' => 'contention']));

        $this->assertTrue($behavior->notify('beforeValidationOnCreate', $model));
        $this->assertSame('2027-01-01 00:15:00', $model->nextRetryAt);
        $behavior->notify('afterCreate', $model);
        $this->assertSame(['block-1'], $this->queued);
    }

    public function testABrokenReportHasNoRetryAndIsQueuedToEscalate()
    {
        $behavior = $this->behavior();
        $model = $this->model($this->report(['class' => 'broken']));

        $this->assertTrue($behavior->notify('beforeValidationOnCreate', $model));
        $this->assertNull($model->nextRetryAt);
        $behavior->notify('afterCreate', $model);
        $this->assertSame(['block-1'], $this->queued);
    }

    public function testAFailedRetryReopensTheBlockAndPlansTheNextRetry()
    {
        $behavior = $this->behavior();
        $model = $this->model(
            $this->stored(['status' => 'open', 'class' => 'service_down', 'firstBlockedAt' => '2027-01-01 00:00:00']),
            $this->stored(['status' => 'retry_due', 'class' => 'service_down', 'firstBlockedAt' => '2027-01-01 00:00:00'])
        );

        $this->assertTrue($behavior->notify('beforeValidationOnUpdate', $model));
        $this->assertSame('2027-01-01 00:30:00', $model->nextRetryAt);
        $behavior->notify('afterUpdate', $model);
        $this->assertSame([['blocked', 'agent-1', 'flaky']], $this->events);
        $this->assertSame(['block-1'], $this->queued);
    }

    public function testResolvingNeedsAResolutionAndStampsTheTime()
    {
        $model = $this->model($this->stored(['status' => 'resolved']), $this->stored());
        $this->assertFalse($this->behavior()->notify('beforeValidationOnUpdate', $model));
        $this->assertStringStartsWith('resolution must be one of', $model->messages[0]);

        $model = $this->model($this->stored(['status' => 'resolved', 'resolution' => 'fixed_by_issue']), $this->stored());
        $this->assertFalse($this->behavior()->notify('beforeValidationOnUpdate', $model));
        $this->assertSame(['resolvedByIssueId is required for fixed_by_issue.'], $model->messages);

        $behavior = $this->behavior();
        $model = $this->model(
            $this->stored(['status' => 'resolved', 'resolution' => 'fixed_by_issue', 'resolvedByIssueId' => 'issue-2']),
            $this->stored()
        );
        $this->assertTrue($behavior->notify('beforeValidationOnUpdate', $model));
        $behavior->notify('afterUpdate', $model);
        $this->assertNotNull($model->resolvedAt);
        $this->assertSame([['resolved', 'agent-1', 'fixed_by_issue']], $this->events);
    }

    public function testAResolvedBlockStaysResolved()
    {
        $resolved = $this->stored(['status' => 'resolved', 'resolution' => 'person']);

        $model = $this->model(array_merge($resolved, ['status' => 'open']), $resolved);
        $this->assertFalse($this->behavior()->notify('beforeValidationOnUpdate', $model));
        $this->assertSame(['An agent block cannot move from resolved to open.'], $model->messages);

        $model = $this->model(array_merge($resolved, ['resolution' => 'cancelled']), $resolved);
        $this->assertFalse($this->behavior()->notify('beforeValidationOnUpdate', $model));
        $this->assertSame(['A resolved agent block cannot be changed.'], $model->messages);
    }

    public function testNothingOfAResolvedBlockChanges()
    {
        $resolved = $this->stored(['status' => 'resolved', 'resolution' => 'person', 'resolvedAt' => '2026-12-27 11:00:00']);

        foreach (['reason' => 'other', 'nextRetryAt' => '2026-12-28 10:00:00', 'blockerIssueId' => 'issue-2'] as $field => $value) {
            $model = $this->model(array_merge($resolved, [$field => $value]), $resolved);
            $this->assertFalse($this->behavior()->notify('beforeValidationOnUpdate', $model), $field);
            $this->assertSame(['A resolved agent block cannot be changed.'], $model->messages);
        }

        $model = $this->model($resolved, $resolved);
        $this->assertTrue($this->behavior()->notify('beforeValidationOnUpdate', $model));
    }

    public function testAChangeIsCheckedAgainstTheLockedRow()
    {
        $loaded = $this->stored(['retryCount' => 1]);
        $locked = $this->stored(['status' => 'retrying', 'retryCount' => 2]);

        $model = $this->model(array_merge($loaded, ['status' => 'retrying']), $loaded);
        $behavior = $this->behavior($locked);
        $this->assertTrue($behavior->notify('beforeValidationOnUpdate', $model));
        $behavior->notify('afterUpdate', $model);
        $this->assertSame(2, $model->retryCount);
        $this->assertSame([], $this->events);

        $model = $this->model(array_merge($loaded, ['reason' => 'late']), $loaded);
        $this->assertFalse(
            $this->behavior($this->stored(['status' => 'resolved', 'resolution' => 'person']))
                ->notify('beforeValidationOnUpdate', $model)
        );
        $this->assertSame(['An agent block cannot move from resolved to open.'], $model->messages);
    }

    public function testNextRetryAtMustBeATime()
    {
        $model = $this->model($this->stored(['status' => 'retry_due', 'nextRetryAt' => 'soon']), $this->stored());
        $this->assertFalse($this->behavior()->notify('beforeValidationOnUpdate', $model));
        $this->assertSame(['nextRetryAt must be a date and time.'], $model->messages);

        $model = $this->model($this->stored(['status' => 'retry_due', 'nextRetryAt' => '2026-12-28T10:00:00Z']), $this->stored());
        $this->assertTrue($this->behavior()->notify('beforeValidationOnUpdate', $model));
        $this->assertSame('2026-12-28 10:00:00', $model->nextRetryAt);
    }

    public function testIdsThatAreNotSingleValuesAreRefused()
    {
        $model = $this->model($this->report(['agentId' => ['agent-1']]));
        $this->assertFalse($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame(['agentId must be an agent this runtime serves.'], $model->messages);

        $model = $this->model($this->report(['issueId' => ['issue-1']]));
        $this->assertFalse($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame(['issueId must be an existing issue.'], $model->messages);
    }

    public function testOnlyAResolvedBlockHasAResolution()
    {
        $model = $this->model($this->stored(['status' => 'escalated', 'resolution' => 'person']), $this->stored());

        $this->assertFalse($this->behavior()->notify('beforeValidationOnUpdate', $model));
        $this->assertSame(['Only a resolved agent block has a resolution.'], $model->messages);
    }

    public function testAReportWritesABlockedEvent()
    {
        $model = $this->model($this->report(['reason' => 'db down']));

        $this->behavior()->notify('afterCreate', $model);
        $this->assertSame([['blocked', 'agent-1', 'db down']], $this->events);
    }

    /**
     * @param  array $overrides
     * @return array
     */
    private function report(array $overrides = [])
    {
        return array_merge([
            'id' => 'block-1',
            'serviceClientId' => 'runtime-client',
            'agentId' => 'agent-1',
            'issueId' => 'issue-1',
            'step' => 'implement',
            'signature' => ' db down ',
            'reason' => null,
            'detail' => null,
            'blockerIssueId' => null,
        ], $overrides);
    }

    /**
     * @param  array $overrides
     * @return array
     */
    private function stored(array $overrides = [])
    {
        return array_merge([
            'id' => 'block-1',
            'issueId' => 'issue-1',
            'projectId' => 'project-1',
            'agentId' => 'agent-1',
            'step' => 'ci_fix',
            'signature' => 'db down',
            'signatureHash' => hash('sha256', 'db down'),
            'reason' => 'flaky',
            'detail' => null,
            'status' => 'open',
            'retryCount' => 1,
            'firstBlockedAt' => '2026-12-27 10:00:00',
            'lastBlockedAt' => '2026-12-27 10:00:00',
            'nextRetryAt' => null,
            'resolvedAt' => null,
            'resolution' => null,
            'resolvedByIssueId' => null,
            'blockerIssueId' => null,
        ], $overrides);
    }

    /**
     * A behaviour with issues issue-1 and issue-2 (project-1), agent-1 served by runtime-client, and events recorded
     * in $this->events. $locked is the row read under lock (null: none, so the snapshot is used).
     *
     * @param  array|null $locked
     * @return agentblockBehavior
     */
    private function behavior(?array $locked = null)
    {
        $this->events = [];
        $this->queued = [];
        $test = $this;

        return new class ($test, $locked) extends agentblockBehavior {
            private $test;
            private $locked;

            public function __construct($test, $locked)
            {
                $this->test = $test;
                $this->locked = $locked;
            }

            protected function classifier(): BlockClassifier
            {
                $config = [];
                require __DIR__ . '/../../../config/agentblocks.php';

                return new BlockClassifier($config['agentBlocks']['rules']);
            }

            protected function references(): AgentBlockReferences
            {
                return new class ($this->locked) extends AgentBlockReferences {
                    private $locked;

                    public function __construct($locked)
                    {
                        $this->locked = $locked;
                    }

                    public function projectOfIssue(string $issueId): ?string
                    {
                        return in_array($issueId, ['issue-1', 'issue-2'], true) ? 'project-1' : null;
                    }

                    public function lockedState(string $blockId): ?array
                    {
                        return $this->locked;
                    }
                };
            }

            protected function runtimeAgents(): RuntimeAgents
            {
                return new class extends RuntimeAgents {
                    public function __construct()
                    {
                    }

                    public function serves(string $oauthClientId, string $agentId): bool
                    {
                        return $oauthClientId === 'runtime-client' && $agentId === 'agent-1';
                    }
                };
            }

            protected function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2027-01-01 00:00:00', new \DateTimeZone('UTC'));
            }

            protected function retryPolicy(): BlockRetryPolicy
            {
                $test = $this->test;
                // One retry made on the issue for the signature.
                $retries = new class extends AgentBlockRetries {
                    public function retriesOf(string $issueId, string $signatureHash): int
                    {
                        return 1;
                    }
                };

                return new class ($test, $retries) extends BlockRetryPolicy {
                    private $test;

                    public function __construct($test, $retries)
                    {
                        parent::__construct(new BlockRetryTimes(15, 15, 60, 5, 3, 120), $retries);
                        $this->test = $test;
                    }

                    public function queue(\Phalcon\Mvc\ModelInterface $block, \DateTimeImmutable $now): void
                    {
                        $this->test->recordQueued((string) $block->id);
                    }
                };
            }

            protected function events(): AgentEvents
            {
                $test = $this->test;

                return new class ($test) extends AgentEvents {
                    private $test;

                    public function __construct($test)
                    {
                        $this->test = $test;
                    }

                    public function record(\Phalcon\Mvc\ModelInterface $block, string $kind, string $agentId, ?string $note): void
                    {
                        $this->test->recordEvent([$kind, $agentId, $note]);
                    }
                };
            }
        };
    }

    /**
     * @param  array $event
     * @return void
     */
    public function recordEvent(array $event)
    {
        $this->events[] = $event;
    }

    /**
     * @param  string $blockId
     * @return void
     */
    public function recordQueued(string $blockId)
    {
        $this->queued[] = $blockId;
    }
}
