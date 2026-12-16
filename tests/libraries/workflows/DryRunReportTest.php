<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\DryRunReport;
use PHPUnit\Framework\TestCase;

/**
 * Tests the cost and egress a dry run reports (Workflows D-013): a preview counts one record change, a request one
 * external call and its body's size, called runs add up, the egress flattens the body and the query, and a step
 * without these keys totals as nothing.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DryRunReportTest extends TestCase
{
    public function testAPreviewCostsOneDatabaseWrite()
    {
        $cost = DryRunReport::cost(['type' => 'preview', 'change' => ['model' => 'Issue', 'id' => 'new']], 7);

        $this->assertSame(['durationMs' => 7, 'dbWrites' => 1, 'externalCalls' => 0, 'payloadBytes' => 0], $cost);
    }

    public function testACallAddsTheCostOfTheRunsItCalled()
    {
        $inner = ['cost' => ['durationMs' => 1, 'dbWrites' => 2, 'externalCalls' => 1, 'payloadBytes' => 10]];

        $call = DryRunReport::cost(['type' => 'call', 'run' => $inner], 5);
        $loop = DryRunReport::cost(['type' => 'loop', 'runs' => [$inner, $inner]], 9);

        $this->assertSame(['durationMs' => 5, 'dbWrites' => 2, 'externalCalls' => 1, 'payloadBytes' => 10], $call);
        $this->assertSame(['durationMs' => 9, 'dbWrites' => 4, 'externalCalls' => 2, 'payloadBytes' => 20], $loop);
    }

    public function testTheEgressFlattensTheBodyAndTheQueryAndIncludesCalledRuns()
    {
        $request = [
            'method' => 'POST',
            'url' => 'https://x.test/a?page=2&filter[k]=v',
            'headers' => [],
            'body' => ['a' => ['b' => 1, 'list' => ['x', 'y']], 'token' => '***'],
        ];
        $request = ['type' => 'connector_request', 'connectionId' => 'c', 'connector' => 'fake', 'operation' => 'op', 'request' => $request];
        $called = ['egress' => [['stepId' => 'inner', 'connectionId' => 'c', 'connector' => 'fake', 'operation' => 'op', 'fields' => []]]];
        $steps = [
            ['nodeId' => 'n1', 'effect' => $request],
            ['nodeId' => 'n2', 'effect' => ['type' => 'call', 'run' => $called]],
            ['nodeId' => 'n3', 'effect' => null],
        ];

        $egress = DryRunReport::egress($steps);

        $this->assertSame(['n1', 'inner'], array_column($egress, 'stepId'));
        $this->assertSame([
            ['path' => 'body.a.b', 'value' => 1],
            ['path' => 'body.a.list.0', 'value' => 'x'],
            ['path' => 'body.a.list.1', 'value' => 'y'],
            ['path' => 'body.token', 'value' => '***'],
            ['path' => 'query.page', 'value' => '2'],
            ['path' => 'query.filter[k]', 'value' => 'v'],
        ], $egress[0]['fields']);
    }

    public function testStepsWithoutACostTotalAsNothing()
    {
        $this->assertSame(DryRunReport::none(), DryRunReport::total([['nodeId' => 'old']]));
        $this->assertSame([], DryRunReport::egress([['nodeId' => 'old']]));
    }

    public function testTheQueryKeepsRepeatedAndDottedKeysAndMasksSensitiveOnes()
    {
        $effect = ['type' => 'connector_request', 'connectionId' => 'c', 'connector' => 'fake', 'operation' => 'op',
            'request' => ['url' => 'https://x.test/a?id=1&id=2&a.b=3&api_key=abc']];

        $fields = DryRunReport::egress([['nodeId' => 'n1', 'effect' => $effect]])[0]['fields'];

        $this->assertSame([
            ['path' => 'query.id', 'value' => '1'],
            ['path' => 'query.id', 'value' => '2'],
            ['path' => 'query.a.b', 'value' => '3'],
            ['path' => 'query.api_key', 'value' => '[REDACTED]'],
        ], $fields);
    }
}
