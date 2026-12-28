<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Clock\MisfirePolicy;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Transform\ExpressionValidator;
use Gaia\Libraries\Transform\TransformCatalog;
use Gaia\Libraries\Transform\TransformError;
use Gaia\Libraries\Transform\TransformLimits;

/**
 * Checks a workflow node's config against the fields its kind takes (see
 * `NodeKindCatalog`): required fields are present, each value has its
 * field's type, a referenced user or agent exists, and no unknown field is
 * sent. A Filter or Switch condition is `{field, operator, value}` or
 * `{expr}`, a transform expression tree checked against the current catalog
 * (Workflows D-017).
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class NodeConfigRules
{
    /**
     * Operators a filter or switch condition may use.
     */
    /** Identifier settings read as plain text at publish and run time; they never evaluate a tree. */
    private const LITERAL_ONLY = ['connection', 'operation', 'eventType', 'toolId'];

    public const OPERATORS = ['equals', 'notEquals', 'contains', 'in', 'notIn', 'empty', 'notEmpty', 'gt', 'lt'];

    /**
     * @var NodeKindCatalog
     */
    private $catalog;

    /**
     * @var ExpressionValidator|null Built on the first expr condition, then reused.
     */
    private $expressionValidator;

    /**
     * @param NodeKindCatalog|null $catalog
     */
    public function __construct(?NodeKindCatalog $catalog = null)
    {
        $this->catalog = $catalog ?: new NodeKindCatalog();
    }

    /**
     * The problems with the config, empty when it is valid.
     *
     * @param  string $category
     * @param  string $kind
     * @param  array  $config
     * @return string[]
     */
    public function errors($category, $kind, array $config)
    {
        $fields = $this->catalog->configFields($category, $kind);
        $errors = [];

        foreach (array_keys($config) as $name) {
            if (!isset($fields[$name])) {
                $errors[] = "config.{$name} is not a setting of {$kind}.";
            }
        }

        foreach ($fields as $name => $field) {
            if (!array_key_exists($name, $config) || $config[$name] === null || $config[$name] === '') {
                if ($field['required']) {
                    $errors[] = "config.{$name} is required for {$kind}.";
                }
                continue;
            }
            $error = $this->valueError($name, $field['type'], $config[$name]);
            if ($error !== null) {
                $errors[] = $error;
            }
        }
        if ($errors === [] && $kind === UserTaskActor::KIND) {
            $errors = UserTaskEscalation::errors($config);
        }
        if ($errors === [] && NodeKindCatalog::joins($category, $kind)) {
            $error = JoinMode::error($config);
            if ($error !== null) {
                $errors[] = $error;
            }
        }

        return $errors;
    }

    /**
     * @param  string $name
     * @param  string $type
     * @param  mixed  $value
     * @return string|null
     */
    private function valueError($name, $type, $value)
    {
        if (NodeKindCatalog::isTree($value) && in_array($name, self::LITERAL_ONLY, true)) {
            return "config.{$name} must be a literal name, not an expression tree.";
        }
        if (NodeKindCatalog::isTree($value) && ($type === 'string' || $type === LoopOverConfig::ITEMS)) {
            return $this->treeError("config.{$name}", $value['expr']);
        }
        $model = NodeKindCatalog::refModel($type);
        if ($model !== null) {
            return $this->refError($name, $model, $value);
        }
        if ($type === 'conditions') {
            return $this->conditionsError("config.{$name}", $value);
        }
        if ($type === TransformStep::TYPE) {
            return TransformStep::error($name, $value) ?? $this->mapTreesError($name, $value);
        }
        if ($type === 'formFields') {
            return UserTaskForm::error($name, $value);
        }
        if ($type === 'escalation') {
            return UserTaskEscalation::error($name, $value);
        }
        if (in_array($type, SubProcessConfig::TYPES, true)) {
            $error = SubProcessConfig::error($name, $type, $value);
            if ($error === null && in_array($type, [SubProcessConfig::INPUT_MAP, SubProcessConfig::OUTPUT_MAP], true)) {
                $error = $this->mapTreesError($name, $value);
            }
            if ($error === null && $type === SubProcessConfig::WORKFLOW && !$this->exists('Workflow', trim($value))) {
                $error = "config.{$name} must name an existing workflow.";
            }

            return $error;
        }
        if (in_array($type, LoopOverConfig::TYPES, true)) {
            return LoopOverConfig::error($name, $type, $value);
        }
        if ($type === 'userList') {
            return $this->userListError($name, $value);
        }
        if ($type === 'cases') {
            return $this->casesError($name, $value);
        }
        if ($type === 'timezone') {
            return $this->timezoneError($name, $value);
        }
        if ($type === 'misfire') {
            return is_string($value) && in_array($value, MisfirePolicy::POLICIES, true)
                ? null
                : "config.{$name} must be one of " . implode(', ', MisfirePolicy::POLICIES) . '.';
        }
        if ($type === 'boolean') {
            return is_bool($value) ? null : "config.{$name} must be true or false.";
        }
        if ($type === 'joinMode') {
            return is_string($value) && in_array($value, JoinMode::MODES, true)
                ? null
                : "config.{$name} must be one of " . implode(', ', JoinMode::MODES) . '.';
        }
        if ($type === 'count') {
            return JoinMode::count(['count' => $value]) === 0
                ? "config.{$name} must be a whole number from 1."
                : null;
        }
        if ($type === 'duration') {
            $error = TimerDuration::error($value, $this->timerMaxDays());

            return $error === null ? null : "config.{$name} {$error}";
        }
        if ($type === StepRetryPolicy::FIELD) {
            return StepRetryPolicy::error($name, $value, $this->runtimeConfig());
        }
        if ($type === 'cron') {
            $error = CronExpression::error($value);

            return $error === null ? null : "config.{$name} {$error}";
        }

        return $this->isText($value) ? null : "config.{$name} must be a non-empty string.";
    }

    /**
     * @param  string $name
     * @param  string $model
     * @param  mixed  $value
     * @return string|null
     */
    private function refError($name, $model, $value)
    {
        if (!$this->isText($value) && !NodeKindCatalog::isTree($value)) {
            return "config.{$name} must be the id of a {$model} or an expression.";
        }
        if (NodeKindCatalog::isTree($value)) {
            return $this->treeError("config.{$name}", $value['expr']);
        }
        if (NodeKindCatalog::isExpression($value) || $this->exists($model, trim($value))) {
            return null;
        }

        return "config.{$name} must name an existing {$model}.";
    }

    /**
     * @param  string $path
     * @param  mixed  $value
     * @return string|null
     */
    private function conditionsError($path, $value)
    {
        if (!$this->isList($value) || $value === []) {
            return "{$path} must be a non-empty list of conditions.";
        }
        foreach ($value as $i => $condition) {
            if (is_array($condition) && array_key_exists('expr', $condition)) {
                $error = $this->exprError("{$path}[{$i}]", $condition);
                if ($error !== null) {
                    return $error;
                }
                continue;
            }
            if (!is_array($condition) || !isset($condition['field']) || !$this->isText($condition['field'])) {
                return "{$path}[{$i}].field is required.";
            }
            if (!isset($condition['operator']) || !in_array($condition['operator'], self::OPERATORS, true)) {
                return "{$path}[{$i}].operator must be one of " . implode(', ', self::OPERATORS) . '.';
            }
        }

        return null;
    }

    /**
     * An `{expr}` condition: nothing else beside the tree, and a tree the current catalog accepts.
     *
     * @param  string $path
     * @param  array  $condition
     * @return string|null
     */
    private function exprError($path, array $condition)
    {
        if (count($condition) !== 1) {
            return "{$path} is an expr condition and holds only expr.";
        }

        return $this->treeError("{$path}.expr", $condition['expr']);
    }

    /**
     * The transform expression trees among a map's values (the map itself is checked by SubProcessConfig).
     *
     * @param  string $name
     * @param  array  $map
     * @return string|null
     */
    private function mapTreesError($name, array $map)
    {
        foreach ($map as $key => $setting) {
            if (NodeKindCatalog::isTree($setting)) {
                $error = $this->treeError("config.{$name}.{$key}", $setting['expr']);
                if ($error !== null) {
                    return $error;
                }
            }
        }

        return null;
    }

    /**
     * A transform expression tree the current catalog accepts, or the problem with it.
     *
     * @param  string $path Where the tree is, for the message
     * @param  mixed  $tree
     * @return string|null
     */
    private function treeError($path, $tree)
    {
        try {
            $this->expressionValidator()->validate($tree, TransformCatalog::VERSION);
        } catch (TransformError $e) {
            $where = $e->path() === '' ? $path : "{$path}.{$e->path()}";

            return "{$where}: {$e->errorCode()}: {$e->getMessage()}";
        }

        return null;
    }

    /**
     * @param  string $name
     * @param  mixed  $value
     * @return string|null
     */
    private function casesError($name, $value)
    {
        if (!$this->isList($value) || $value === []) {
            return "config.{$name} must be a non-empty list of cases.";
        }
        $keys = [];
        foreach ($value as $i => $case) {
            if (!is_array($case) || !isset($case['key']) || !$this->isText($case['key'])) {
                return "config.{$name}[{$i}].key is required.";
            }
            if ($case['key'] === NodeKindCatalog::DEFAULT_PORT || in_array($case['key'], $keys, true)) {
                return "config.{$name}[{$i}].key must be unique and not '" . NodeKindCatalog::DEFAULT_PORT . "'.";
            }
            $keys[] = $case['key'];
            $error = $this->conditionsError("config.{$name}[{$i}].conditions", isset($case['conditions']) ? $case['conditions'] : null);
            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    /**
     * @param  string $name
     * @param  mixed  $value
     * @return string|null
     */
    private function userListError($name, $value)
    {
        if (!$this->isList($value) || $value === []) {
            return "config.{$name} must be a non-empty list of users.";
        }
        foreach ($value as $i => $user) {
            $error = $this->refError("{$name}[{$i}]", 'User', $user);
            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    /**
     * @param  string $name
     * @param  mixed  $value
     * @return string|null
     */
    private function timezoneError($name, $value)
    {
        $names = \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC);

        return is_string($value) && in_array($value, $names, true) ? null : "config.{$name} must be an IANA timezone name, such as Europe/Berlin.";
    }

    /**
     * @param  mixed $value
     * @return bool
     */
    private function isText($value)
    {
        return is_string($value) && trim($value) !== '';
    }

    /**
     * @param  mixed $value
     * @return bool
     */
    private function isList($value)
    {
        return is_array($value) && ($value === [] || array_keys($value) === range(0, count($value) - 1));
    }

    /**
     * @return ExpressionValidator
     */
    protected function expressionValidator()
    {
        if ($this->expressionValidator === null) {
            $this->expressionValidator = new ExpressionValidator(TransformCatalog::discover(), TransformLimits::fromSettings());
        }

        return $this->expressionValidator;
    }

    /**
     * @return RuntimeConfig
     */
    protected function runtimeConfig()
    {
        return RuntimeConfig::fromSettings();
    }

    /**
     * The longest a delay may wait, in days.
     *
     * @return int
     */
    protected function timerMaxDays()
    {
        return RuntimeConfig::fromSettings()->timerMaxDays();
    }

    /**
     * Whether a live (not deleted) row of the model has this id.
     *
     * @param  string $model
     * @param  string $id
     * @return bool
     */
    protected function exists($model, $id)
    {
        return (new LiveRecords())->exists($model, $id);
    }
}
