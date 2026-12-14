<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Clock\ScheduleDefinition;
use Gaia\Libraries\Clock\ScheduleSource;
use Gaia\Libraries\Runtime\RuntimeConfig;

/**
 * The schedules the schedule trigger nodes of Active workflows own (Clock D-005): one per node, named
 * `workflow:<workflowId>:<nodeId>`, owner type `workflownode` with the node as owner, the node's `cron` read in its
 * `timezone` (UTC when empty) with its `misfirePolicy` (the configured default when empty). Each slot queues a
 * `workflow.schedule.start` job with the workflow and node ids, which ScheduleTriggerEvents turns into outbox rows.
 * A node whose settings cannot make a schedule (saved before they were checked) is left out, so it never fires.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowSchedules implements ScheduleSource
{
    public const OWNER_TYPE = 'workflownode';

    /**
     * The job kind each slot of a workflow schedule queues.
     */
    public const JOB_KIND = 'workflow.schedule.start';

    /**
     * The lane of that job: it only writes outbox rows.
     */
    public const LANE = 'internal';

    /**
     * @var RuntimeConfig
     */
    private $config;

    /**
     * @var ActiveTriggerNodes
     */
    private $nodes;

    /**
     * @param RuntimeConfig           $config For checking the definitions as Schedules will
     * @param ActiveTriggerNodes|null $nodes
     */
    public function __construct(RuntimeConfig $config, ?ActiveTriggerNodes $nodes = null)
    {
        $this->config = $config;
        $this->nodes = $nodes ?? new ActiveTriggerNodes();
    }

    /**
     * {@inheritdoc}
     */
    public function ownerType(): string
    {
        return self::OWNER_TYPE;
    }

    /**
     * The schedules of every Active workflow.
     *
     * {@inheritdoc}
     */
    public function declared(): array
    {
        return $this->definitions(null);
    }

    /**
     * The schedules of one workflow: none unless it is Active.
     *
     * @param  string $workflowId
     * @return array Definitions keyed by schedule name
     */
    public function declaredFor(string $workflowId): array
    {
        return $this->definitions($workflowId);
    }

    /**
     * The start of the names of a workflow's schedules.
     *
     * @param  string $workflowId
     * @return string
     */
    public static function prefix(string $workflowId): string
    {
        return 'workflow:' . $workflowId . ':';
    }

    /**
     * The name of a schedule trigger node's schedule.
     *
     * @param  string $workflowId
     * @param  string $nodeId
     * @return string
     */
    public static function name(string $workflowId, string $nodeId): string
    {
        return self::prefix($workflowId) . $nodeId;
    }

    /**
     * @param  string|null $workflowId Only this workflow's; every Active workflow's when null
     * @return array
     */
    private function definitions(?string $workflowId): array
    {
        $definitions = [];
        foreach ($this->nodes->ofKind(TriggerEventCatalog::SCHEDULE, $workflowId) as $node) {
            $name = self::name($node['workflowId'], $node['nodeId']);
            $definition = $this->definition($node);
            if ($this->isValid($name, $definition)) {
                $definitions[$name] = $definition;
            }
        }

        return $definitions;
    }

    /**
     * @param  array $node See ActiveTriggerNodes::ofKind
     * @return array
     */
    private function definition(array $node): array
    {
        $config = $node['config'];

        return [
            'ownerId' => $node['nodeId'],
            'workspaceId' => $node['workspaceId'] ?? null,
            'expression' => $config['cron'] ?? null,
            'timezone' => self::text($config['timezone'] ?? null),
            'misfirePolicy' => self::text($config['misfirePolicy'] ?? null),
            'jobKind' => self::JOB_KIND,
            'lane' => self::LANE,
            'payload' => ['workflowId' => $node['workflowId'], 'nodeId' => $node['nodeId']],
        ];
    }

    /**
     * @param  string $name
     * @param  array  $definition
     * @return bool Whether Schedules would take the definition and it ever occurs
     */
    private function isValid(string $name, array $definition): bool
    {
        try {
            $schedule = new ScheduleDefinition(
                ['name' => $name, 'ownerType' => self::OWNER_TYPE] + $definition,
                $this->config
            );
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

            return $schedule->occurrences()->nextAfter($now) !== null;
        } catch (\InvalidArgumentException $e) {
            return false;
        }
    }

    /**
     * @param  mixed $value
     * @return string|null The value when it is a non-empty string
     */
    private static function text($value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
