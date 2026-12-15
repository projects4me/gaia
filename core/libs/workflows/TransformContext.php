<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Transform\Evaluator;
use Gaia\Libraries\Transform\TransformError;

/**
 * Evaluates transform expressions (Transform language) inside a workflow run (Workflows D-017): the context holds the
 * roots brace expressions read (RunContext::values(): the payload such as `issue`, plus `workflow`, `run` and `step`),
 * `now` (the step's time, ISO 8601 in UTC; expressions never read the clock) and `vars` (the run's vars, which
 * transform steps set, D-019; empty until one does), and expressions are evaluated with the catalog version of the version the run is pinned to
 * (WorkflowCatalogVersion), resolved on the first evaluation. A TransformError becomes a WorkflowStepException
 * (`non_retryable`) whose message names where in the node's config the failing node is.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TransformContext
{
    /**
     * @var array
     */
    private $values;

    /**
     * @var \DateTimeImmutable
     */
    private $now;

    /**
     * @var string|null
     */
    private $versionId;

    /**
     * @var WorkflowCatalogVersion
     */
    private $catalogs;

    /**
     * @var Evaluator|null
     */
    private $evaluator;

    /**
     * @var int|null
     */
    private $catalogVersion;

    /**
     * @param array                       $values    What the run's expressions read (RunContext::values())
     * @param \DateTimeImmutable|null     $now       The step's time; the current time when null
     * @param string|null                 $versionId The Workflowversion the run is pinned to; null for a draft
     * @param WorkflowCatalogVersion|null $catalogs
     * @param Evaluator|null              $evaluator
     */
    public function __construct(
        array $values,
        ?\DateTimeImmutable $now = null,
        ?string $versionId = null,
        ?WorkflowCatalogVersion $catalogs = null,
        ?Evaluator $evaluator = null
    ) {
        $this->values = $values;
        $this->now = $now ?: new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->versionId = $versionId;
        $this->catalogs = $catalogs ?: new WorkflowCatalogVersion();
        $this->evaluator = $evaluator;
    }

    /**
     * The context of a run's step, evaluated with the run's pinned catalog version.
     *
     * @param  RunContext                  $context
     * @param  WorkflowCatalogVersion|null $catalogs
     * @return self
     */
    public static function forRun(RunContext $context, ?WorkflowCatalogVersion $catalogs = null): self
    {
        return new self($context->values(), null, $context->versionId, $catalogs);
    }

    /**
     * The input context an expression reads (Transform doc §2.1).
     *
     * @return array
     */
    public function context(): array
    {
        $now = $this->now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');

        return ['now' => $now] + $this->values + ['vars' => []];
    }

    /**
     * @param  mixed  $expression The decoded JSON tree
     * @param  string $path       Where the expression is in the node's config, e.g. `conditions[0].expr`
     * @return mixed
     * @throws WorkflowStepException When the expression is refused or fails.
     */
    public function evaluate($expression, string $path)
    {
        try {
            return $this->evaluator()->evaluate($expression, $this->context(), $this->catalogVersion());
        } catch (TransformError $e) {
            $where = $e->path() === '' ? $path : "{$path}.{$e->path()}";

            throw new WorkflowStepException("{$where}: {$e->errorCode()}: {$e->getMessage()}", 0, $e);
        }
    }

    /**
     * Evaluates an `expr` condition, which must give a boolean.
     *
     * @param  mixed  $expression
     * @param  string $path
     * @return bool
     * @throws WorkflowStepException When the expression fails or gives anything but a boolean.
     */
    public function condition($expression, string $path): bool
    {
        $result = $this->evaluate($expression, $path);
        if (!is_bool($result)) {
            throw new WorkflowStepException(sprintf(
                '%s: %s: The condition must give a boolean, not %s',
                $path,
                TransformError::TYPE_MISMATCH,
                $result === null ? 'null' : gettype($result)
            ));
        }

        return $result;
    }

    /**
     * @return int
     */
    private function catalogVersion(): int
    {
        if ($this->catalogVersion === null) {
            $this->catalogVersion = $this->catalogs->forVersion($this->versionId);
        }

        return $this->catalogVersion;
    }

    /**
     * @return Evaluator
     */
    private function evaluator(): Evaluator
    {
        if ($this->evaluator === null) {
            $this->evaluator = Evaluator::fromSettings();
        }

        return $this->evaluator;
    }
}
