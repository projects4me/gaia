<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Telemetry\LogRedactor;
use Gaia\Libraries\Telemetry\SecureFieldCatalog;

/**
 * What a dry run reports besides its trace (Workflows D-013): the cost of each step and the egress, which fields would
 * leave in the requests the connector steps recorded.
 *
 * - cost: `{durationMs, dbWrites, externalCalls, payloadBytes}`. `durationMs` is the step's measured time, `dbWrites` the
 *   record changes its preview reports (one per previewed action), `externalCalls` one per recorded request and
 *   `payloadBytes` the size of that request's masked JSON body (the query is not counted). A sub-process or loop step adds the totals of the runs it called.
 * - egress: one entry per recorded request, `{stepId, connectionId, connector, operation, fields: [{path, value}]}`;
 *   the fields are the flattened paths of the body (`body.a.b`, a list item `body.items.0`) and of the query parameters
 *   (`query.name`). The values are those of the request preview, so they are masked as it is (Integrations D-010).
 *   The requests of called workflows are included.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DryRunReport
{
    /**
     * @return array A cost with nothing counted.
     */
    public static function none()
    {
        return ['durationMs' => 0, 'dbWrites' => 0, 'externalCalls' => 0, 'payloadBytes' => 0];
    }

    /**
     * The cost of a taken step.
     *
     * @param  array|null $effect     The step's effect.
     * @param  int        $durationMs
     * @return array
     */
    public static function cost($effect, $durationMs)
    {
        $cost = ['durationMs' => (int) $durationMs] + self::none();
        $type = is_array($effect) && isset($effect['type']) ? $effect['type'] : null;
        if ($type === DryRunStep::PREVIEW) {
            $cost['dbWrites'] = 1;
        } elseif ($type === DryRunConnectorStep::CONNECTOR_REQUEST) {
            $body = $effect['request']['body'] ?? null;
            $cost['externalCalls'] = 1;
            $cost['payloadBytes'] = $body === null ? 0 : strlen((string) json_encode($body));
        } elseif ($type === DryRunCalls::CALL || $type === DryRunCalls::LOOP) {
            foreach (self::calledRuns($effect) as $run) {
                $called = is_array($run['cost'] ?? null) ? $run['cost'] : [];
                foreach (['dbWrites', 'externalCalls', 'payloadBytes'] as $name) {
                    $cost[$name] += (int) ($called[$name] ?? 0);
                }
            }
        }

        return $cost;
    }

    /**
     * The costs of a run's steps, added up. A called workflow's cost is in its calling step already.
     *
     * @param  array[] $steps Each with a `cost`.
     * @return array
     */
    public static function total(array $steps)
    {
        $total = self::none();
        foreach ($steps as $step) {
            foreach ($total as $name => $value) {
                $total[$name] = $value + (int) ($step['cost'][$name] ?? 0);
            }
        }

        return $total;
    }

    /**
     * The egress of a run's steps, called workflows' included.
     *
     * @param  array[] $steps
     * @return array[]
     */
    public static function egress(array $steps)
    {
        $entries = [];
        foreach ($steps as $step) {
            $effect = $step['effect'] ?? null;
            $type = is_array($effect) ? ($effect['type'] ?? null) : null;
            if ($type === DryRunConnectorStep::CONNECTOR_REQUEST) {
                $entries[] = [
                    'stepId' => $step['nodeId'],
                    'connectionId' => $effect['connectionId'],
                    'connector' => $effect['connector'],
                    'operation' => $effect['operation'],
                    'fields' => self::fields($effect['request'] ?? []),
                ];
            } elseif ($type === DryRunCalls::CALL || $type === DryRunCalls::LOOP) {
                foreach (self::calledRuns($effect) as $run) {
                    $entries = array_merge($entries, is_array($run['egress'] ?? null) ? $run['egress'] : []);
                }
            }
        }

        return $entries;
    }

    /**
     * The flattened paths of a request's body and query parameters, with their values.
     *
     * @param  array $request As Connector::preview returns it, masked.
     * @return array[] {path, value}
     */
    private static function fields(array $request)
    {
        $fields = [];
        if (isset($request['body']) && is_array($request['body'])) {
            self::flatten('body', $request['body'], $fields);
        }
        $query = parse_url((string) ($request['url'] ?? ''), PHP_URL_QUERY);
        if (is_string($query) && $query !== '') {
            $redactor = new LogRedactor(new SecureFieldCatalog());
            // by hand, not parse_str: that renames keys with dots and keeps only the last of a repeated key
            foreach (explode('&', $query) as $pair) {
                if ($pair === '') {
                    continue;
                }
                $parts = explode('=', $pair, 2);
                $name = urldecode($parts[0]);
                $value = urldecode($parts[1] ?? '');
                $fields[] = ['path' => 'query.' . $name, 'value' => $redactor->isSensitiveKey($name) ? LogRedactor::MASK : $value];
            }
        }

        return $fields;
    }

    /**
     * @param  array $effect A call or loop effect.
     * @return array[] The runs it called.
     */
    private static function calledRuns(array $effect)
    {
        return $effect['type'] === DryRunCalls::CALL ? [$effect['run'] ?? []] : ($effect['runs'] ?? []);
    }

    /**
     * @param  string $path
     * @param  mixed  $value
     * @param  array  $fields Receives {path, value} for each leaf.
     * @return void
     */
    private static function flatten($path, $value, array &$fields)
    {
        if (is_array($value) && $value !== []) {
            foreach ($value as $key => $item) {
                self::flatten($path . '.' . $key, $item, $fields);
            }

            return;
        }
        $fields[] = ['path' => $path, 'value' => $value];
    }
}
