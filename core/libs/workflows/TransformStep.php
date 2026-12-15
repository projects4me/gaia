<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * The transform action (Workflows D-019; Transform language §8, PP-011): a pure step that computes named values for
 * the later steps of its run. Its `outputs` setting maps each name (letters, digits and underscores, not starting with
 * a digit) to a transform expression tree `{"expr": <tree>}`. Every output is evaluated against the run as the step
 * found it (TransformContext: so one output does not read another of the same step), then the results are merged
 * into the run's vars (RunContext::setVars), which later steps read as `vars` (`{vars.name}` or `{"field":
 * "vars.name"}`). The results are also the step's outputs. A failing expression fails the step `non_retryable`, its
 * message naming `outputs.<name>.expr` and the tree's path.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TransformStep
{
    /**
     * The action kind.
     */
    public const KIND = 'transform';

    /**
     * The setting holding the named expressions, and its config field type.
     */
    public const FIELD = 'outputs';
    public const TYPE = 'transformOutputs';

    /**
     * The port the step goes on by.
     */
    public const PORT = 'next';

    /**
     * What an output's name must look like: it is read as a path segment (`vars.<name>`).
     */
    public const NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    /**
     * Whether a node of this category and kind is a transform step.
     *
     * @param  string $category
     * @param  string $kind
     * @return bool
     */
    public static function is($category, $kind)
    {
        return $category === NodeKindCatalog::ACTION && $kind === self::KIND;
    }

    /**
     * The problem with the shape of an `outputs` setting, or null: a non-empty object of valid names, each holding a
     * tree. The trees themselves are checked against the catalog by NodeConfigRules.
     *
     * @param  string $name  The setting's name
     * @param  mixed  $value
     * @return string|null
     */
    public static function error($name, $value)
    {
        if (!is_array($value) || $value === [] || array_keys($value) === range(0, count($value) - 1)) {
            return "config.{$name} must be an object of name => {\"expr\": <tree>}.";
        }
        foreach ($value as $output => $setting) {
            if (!preg_match(self::NAME_PATTERN, (string) $output)) {
                return "config.{$name}.{$output} must be named with letters, digits and underscores, not starting with a digit.";
            }
            if (!NodeKindCatalog::isTree($setting)) {
                return "config.{$name}.{$output} must be a transform expression {\"expr\": <tree>}.";
            }
        }

        return null;
    }

    /**
     * Evaluates every output and merges the results into the run's vars.
     *
     * @param  array      $config
     * @param  RunContext $context
     * @return array The results by name: the step's outputs.
     * @throws WorkflowStepException When the setting is out of shape or an expression fails.
     */
    public function run(array $config, RunContext $context)
    {
        $setting = $config[self::FIELD] ?? null;
        $error = self::error(self::FIELD, $setting);
        if ($error !== null) {
            throw new WorkflowStepException($error);
        }
        $transform = TransformContext::forRun($context);
        $results = [];
        foreach ($setting as $name => $tree) {
            $results[(string) $name] = $transform->evaluate($tree['expr'], self::FIELD . ".{$name}.expr");
        }
        $context->setVars($results);

        return $results;
    }
}
