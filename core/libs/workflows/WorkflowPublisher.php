<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Transform\TransformCatalog;
use Gaia\MVC\Models\Workflow;
use Gaia\MVC\Models\Workflowversion;
use function Gaia\Libraries\Utils\create_guid;

/**
 * Publishes a workflow's draft as an immutable Workflowversion (PP-015, Workflows D-001). Both ways in use it:
 * `POST /workflowversion {workflowId}` (workflowversionBehavior stamps the row from `plan`, then
 * WorkflowPublishComponent `activate`s the workflow in the same transaction) and `PATCH /workflow status=Active`
 * (workflowBehavior takes the number from `plan` and, for a change, `record`s the version after the update). A draft
 * that does not run, or that equals the latest version, is not published; the unique (workflowId, number) index
 * refuses a second publish of the same number. Both ways check the draft's projected load first
 * (PublishCapacityCheck, PP-018 §6.3) and store the verdict on the version.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowPublisher
{
    /**
     * Prefix of the per-workflow advisory lock key (pg_advisory_xact_lock(hashtext(prefix || workflowId))), shared
     * with WorkflowVersionBackfill so publishes and the backfill of one workflow run one at a time.
     */
    public const LOCK_PREFIX = 'workflow.version:';

    /**
     * @var WorkflowSnapshot
     */
    private $snapshots;

    /**
     * @var WorkflowGraph
     */
    private $graph;

    /**
     * @param WorkflowSnapshot|null $snapshots
     * @param WorkflowGraph|null    $graph
     */
    public function __construct(?WorkflowSnapshot $snapshots = null, ?WorkflowGraph $graph = null)
    {
        $this->snapshots = $snapshots ?: new WorkflowSnapshot();
        $this->graph = $graph ?: new WorkflowGraph();
    }

    /**
     * What publishing the workflow's current draft would do.
     *
     * @param  string $workflowId
     * @return WorkflowPublication
     */
    public function plan(string $workflowId): WorkflowPublication
    {
        $this->lock($workflowId);
        list($nodes, $edges) = $this->draft($workflowId);
        $snapshot = $this->snapshots->build($nodes, $edges);

        return new WorkflowPublication(
            $snapshot,
            $this->snapshots->hash($snapshot),
            array_merge(
                $this->graph->errors($nodes, $edges),
                $this->targetErrors($workflowId, $nodes),
                $this->connectorErrors($workflowId, $nodes, $edges),
                $this->webhookErrors($workflowId, $nodes),
                $this->createIssueErrors($workflowId, $nodes),
                $this->lookupErrors($workflowId, $nodes)
            ),
            $this->latest($workflowId),
            $this->currentVersion($workflowId)
        );
    }

    /**
     * The number of the workflow's latest version, 0 when it has none.
     *
     * @param  string $workflowId
     * @return int
     */
    public function latestNumber(string $workflowId): int
    {
        $latest = $this->latest($workflowId);

        return $latest === null ? 0 : (int) $latest['number'];
    }

    /**
     * Fill a new version row from a publishable plan.
     *
     * @param  Workflowversion|object $version
     * @param  WorkflowPublication    $plan
     * @param  string|null            $userId Who publishes
     * @return void
     */
    public function stamp($version, WorkflowPublication $plan, ?string $userId): void
    {
        $version->number = $plan->number();
        $version->graph = $this->snapshots->encode($plan->snapshot());
        $version->graphHash = $plan->hash();
        $version->transformCatalogVersion = TransformCatalog::VERSION;
        $version->publishedBy = $userId !== null && $userId !== '' ? $userId : null;
        $version->publishedAt = gmdate('Y-m-d H:i:s');
    }

    /**
     * Write a planned change as the workflow's next version, inside the caller's transaction. The plan rides on the
     * row (`publication`, not a column) so the version's behaviour stamps it as planned, rather than planning again
     * after the workflow already carries the new number.
     *
     * @param  string              $workflowId
     * @param  WorkflowPublication $plan     A plan with no refusals
     * @param  array|null          $capacity The capacity check's verdict (`PublishCapacityCheck::check`), stored as is
     * @return Workflowversion
     * @throws \RuntimeException When the version is refused, so the caller's transaction rolls back
     */
    public function record(string $workflowId, WorkflowPublication $plan, ?array $capacity = null): Workflowversion
    {
        $version = new Workflowversion();
        $version->id = create_guid();
        $version->workflowId = $workflowId;
        $version->publication = $plan;
        $version->capacityVerdict = $capacity === null ? null : self::encodeVerdict($capacity);
        if (!$version->save()) {
            throw new \RuntimeException('The workflow version was not written: ' . self::messages($version));
        }

        return $version;
    }

    /**
     * Make the workflow Active at its latest version (workflowBehavior sets the number), inside the caller's
     * transaction.
     *
     * @param  string $workflowId
     * @return Workflow
     * @throws \RuntimeException When there is no such workflow or it cannot be saved, so the transaction rolls back
     */
    public function activate(string $workflowId): Workflow
    {
        $workflow = Workflow::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $workflowId],
        ]);
        if (!$workflow) {
            throw new \RuntimeException('There is no workflow ' . $workflowId . ' to activate.');
        }
        $workflow->status = WorkflowStatus::ACTIVE;
        if (!$workflow->save()) {
            throw new \RuntimeException('The workflow was not activated: ' . self::messages($workflow));
        }

        return $workflow;
    }

    /**
     * Take the workflow's publish lock until the caller's transaction ends, so two publishes of one workflow plan one
     * after the other and the second sees the first's version ("No changes since version N.") instead of failing on
     * the unique (workflowId, number) index. Outside a transaction the lock is released at once.
     *
     * @param  string $workflowId
     * @return void
     */
    protected function lock(string $workflowId): void
    {
        (new Workflowversion())->getWriteConnection()->fetchOne(
            'SELECT pg_advisory_xact_lock(hashtext(?))',
            \Phalcon\Db\Enum::FETCH_NUM,
            [self::LOCK_PREFIX . $workflowId]
        );
    }

    /**
     * The problems with the workflows the draft's sub-processes call (SubProcessTargets).
     *
     * @param  string  $workflowId
     * @param  array[] $nodes
     * @return string[]
     */
    protected function targetErrors(string $workflowId, array $nodes): array
    {
        return (new SubProcessTargets())->errors($workflowId, $nodes);
    }

    /**
     * The problems with the draft's connector actions: the workflow's kind, connections, operations, inputs and
     * outcome ports (ConnectorActionTargets, Workflows D-015).
     *
     * @param  string  $workflowId
     * @param  array[] $nodes
     * @param  array[] $edges
     * @return string[]
     */
    protected function connectorErrors(string $workflowId, array $nodes, array $edges): array
    {
        return (new ConnectorActionTargets())->errors($workflowId, $nodes, $edges);
    }

    /**
     * The problems with the draft's inbound_webhook triggers: the workflow's kind, connections and event types
     * (InboundWebhookTargets, Workflows D-016).
     *
     * @param  string  $workflowId
     * @param  array[] $nodes
     * @return string[]
     */
    protected function webhookErrors(string $workflowId, array $nodes): array
    {
        return (new InboundWebhookTargets())->errors($workflowId, $nodes);
    }

    /**
     * The problems with the draft's create_issue steps: the project and type they name (CreateIssueTargets,
     * Workflows D-022).
     *
     * @param  string  $workflowId
     * @param  array[] $nodes
     * @return string[]
     */
    protected function createIssueErrors(string $workflowId, array $nodes): array
    {
        return (new CreateIssueTargets())->errors($workflowId, $nodes);
    }

    /**
     * The problems with the literal issue lookup values the draft's steps fix (LookupValueTargets, Workflows D-025).
     *
     * @param  string  $workflowId
     * @param  array[] $nodes
     * @return string[]
     */
    protected function lookupErrors(string $workflowId, array $nodes): array
    {
        return (new LookupValueTargets())->errors($workflowId, $nodes);
    }

    /**
     * The workflow's draft nodes and edges.
     *
     * @param  string $workflowId
     * @return array [nodes, edges]
     */
    protected function draft(string $workflowId): array
    {
        $reader = new WorkflowGraphReader();

        return [$reader->nodes($workflowId), $reader->edges($workflowId)];
    }

    /**
     * The workflow's stored `version`, 0 when there is no such workflow.
     *
     * @param  string $workflowId
     * @return int
     */
    protected function currentVersion(string $workflowId): int
    {
        $workflow = (new WorkflowGraphReader())->workflow($workflowId);

        return $workflow === null ? 0 : (int) $workflow['version'];
    }

    /**
     * The workflow's latest version as ['id', 'number', 'graphHash'], or null.
     *
     * @param  string $workflowId
     * @return array|null
     */
    protected function latest(string $workflowId): ?array
    {
        $version = Workflowversion::findFirst([
            'conditions' => 'workflowId = :workflowId: AND deleted = false',
            'bind' => ['workflowId' => $workflowId],
            'order' => 'number DESC',
        ]);
        if (!$version) {
            return null;
        }

        return ['id' => (string) $version->id, 'number' => (int) $version->number, 'graphHash' => (string) $version->graphHash];
    }

    /**
     * The capacity verdict as stored in `Workflowversion.capacityVerdict`.
     *
     * @param  array $verdict
     * @return string
     */
    public static function encodeVerdict(array $verdict): string
    {
        return (string) json_encode($verdict, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * @param  \Phalcon\Mvc\ModelInterface $model
     * @return string
     */
    private static function messages($model): string
    {
        $messages = [];
        foreach ($model->getMessages() as $message) {
            $messages[] = $message->getMessage();
        }

        return implode(' ', $messages);
    }
}
