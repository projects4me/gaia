<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Runtime\NeedsAttentionJobError;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\RateLimitedJobError;
use Gaia\Libraries\Runtime\RetryableJobError;
use Gaia\Libraries\Workflows\ErrorPorts;
use Gaia\Libraries\Workflows\NodeKindCatalog;
use Gaia\Libraries\Workflows\StepTimeoutError;
use Gaia\Libraries\Workflows\WorkflowStepException;
use PHPUnit\Framework\TestCase;

/**
 * Tests the error ports of a step (Workflows D-008): which nodes have them, the class a failure has and the ports it
 * may take, its own first.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ErrorPortsTest extends TestCase
{
    /**
     * @dataProvider failures
     * @param \Throwable $error
     * @param string     $class
     * @return void
     */
    public function testAFailureHasTheClassOfItsError(\Throwable $error, string $class)
    {
        $this->assertSame($class, ErrorPorts::classOf($error));
    }

    /**
     * @return array
     */
    public static function failures()
    {
        return [
            'a step exception is not retryable' => [new WorkflowStepException('Bad setting.'), 'non_retryable'],
            'any other throwable is retryable' => [new \RuntimeException('Reset.'), 'retryable'],
            'a retryable job error' => [new RetryableJobError('502'), 'retryable'],
            'rate limited counts as retryable' => [new RateLimitedJobError('429', '30'), 'retryable'],
            'a non-retryable job error' => [new NonRetryableJobError('404'), 'non_retryable'],
            'needs attention' => [new NeedsAttentionJobError('401'), 'needs_attention'],
            'a step timeout' => [new StepTimeoutError('No answer.'), 'timeout'],
        ];
    }

    /**
     * @return void
     */
    public function testAFailureTakesItsOwnPortFirstThenTheCatchAll()
    {
        $this->assertSame(['error:non_retryable', 'error'], ErrorPorts::forClass('non_retryable'));
    }

    /**
     * @return void
     */
    public function testOnlyRetryableAndTimeoutFailuresAreRetried()
    {
        $this->assertSame(
            [true, true, false, false],
            array_map([ErrorPorts::class, 'retried'], ['retryable', 'timeout', 'non_retryable', 'needs_attention'])
        );
    }

    /**
     * @return void
     */
    public function testActionsAndActorsHaveErrorPortsAndOtherNodesNone()
    {
        $catalog = new NodeKindCatalog();
        $all = ['error', 'error:retryable', 'error:non_retryable', 'error:needs_attention', 'error:timeout'];

        $this->assertSame($all, $catalog->errorPorts('action', 'set_field'));
        $this->assertSame($all, $catalog->errorPorts('actor', 'ask_user'));
        $this->assertSame([], $catalog->errorPorts('action', 'end'));
        $this->assertSame([], $catalog->errorPorts('condition', 'filter'));
        $this->assertSame([], $catalog->errorPorts('timer', 'delay'));
        $this->assertSame([], $catalog->errorPorts('flow', 'join'));
        $this->assertSame([], $catalog->errorPorts('action', 'no_such_kind'));
    }
}
