<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ConnectorLimits;
use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ExecutionContext;
use Gaia\Libraries\Integrations\OperationResult;
use Gaia\Libraries\Runtime\JobError;
use Gaia\Libraries\Runtime\NeedsAttentionJobError;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\RateLimitedJobError;
use Gaia\Libraries\Runtime\RetryableJobError;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for connector error classification: each class maps onto the runtime's job error of the same class
 * (Runtime D-003), HTTP statuses classify as the runtime's do except the connector's extra retryable statuses, and a
 * business outcome is a result, not an error.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectorErrorTest extends TestCase
{
    /**
     * A retryable error becomes a RetryableJobError wrapping it.
     *
     * @return void
     */
    public function testRetryable()
    {
        $error = ConnectorError::retryable('Timed out.');

        $job = $error->toJobError();
        $this->assertSame(JobError::RETRYABLE, $error->errorClass());
        $this->assertInstanceOf(RetryableJobError::class, $job);
        $this->assertSame('Timed out.', $job->getMessage());
        $this->assertSame($error, $job->getPrevious());
    }

    /**
     * A rate limit keeps its Retry-After, which the runtime reads to requeue the job.
     *
     * @return void
     */
    public function testRateLimitedKeepsRetryAfter()
    {
        $error = ConnectorError::rateLimited('Slow down.', ' 30 ');

        $job = $error->toJobError();
        $this->assertSame(JobError::RATE_LIMITED, $error->errorClass());
        $this->assertSame('30', $error->retryAfter());
        $this->assertSame(429, $error->httpStatus());
        $this->assertInstanceOf(RateLimitedJobError::class, $job);
        $this->assertSame('30', $job->retryAfter());
        $now = new \DateTimeImmutable('2026-12-15 10:00:00', new \DateTimeZone('UTC'));
        $this->assertEquals($now->modify('+30 seconds'), $job->retryAt($now));
    }

    /**
     * A blank Retry-After gives no time to wait for, so the error is retryable, as fromHttpStatus() classes it.
     *
     * @return void
     */
    public function testRateLimitedWithoutRetryAfterIsRetryable()
    {
        $error = ConnectorError::rateLimited('Slow down.', ' ');

        $this->assertSame(JobError::RETRYABLE, $error->errorClass());
        $this->assertSame(429, $error->httpStatus());
        $this->assertInstanceOf(RetryableJobError::class, $error->toJobError());
    }

    /**
     * A non-retryable error becomes a NonRetryableJobError.
     *
     * @return void
     */
    public function testNonRetryable()
    {
        $error = ConnectorError::nonRetryable('Bad input.', null, 422);

        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
        $this->assertInstanceOf(NonRetryableJobError::class, $error->toJobError());
        $this->assertSame(422, $error->toJobError()->getCode());
    }

    /**
     * An error a person has to fix becomes a NeedsAttentionJobError.
     *
     * @return void
     */
    public function testNeedsAttention()
    {
        $error = ConnectorError::needsAttention('Token revoked.');

        $this->assertSame(JobError::NEEDS_ATTENTION, $error->errorClass());
        $this->assertInstanceOf(NeedsAttentionJobError::class, $error->toJobError());
    }

    /**
     * HTTP statuses classify as the runtime's mapping does.
     *
     * @dataProvider httpStatuses
     * @param int $status
     * @param string|null $retryAfter
     * @param string $class
     * @return void
     */
    public function testHttpStatusClassification(int $status, ?string $retryAfter, string $class)
    {
        $error = ConnectorError::fromHttpStatus($status, 'Failed.', $retryAfter);

        $this->assertSame($class, $error->errorClass());
        $this->assertSame($status, $error->httpStatus());
        $this->assertSame($class, $error->toJobError()->errorClass());
    }

    /**
     * @return array
     */
    public static function httpStatuses(): array
    {
        return [
            '500' => [500, null, JobError::RETRYABLE],
            '503' => [503, null, JobError::RETRYABLE],
            '408' => [408, null, JobError::RETRYABLE],
            '429 with Retry-After' => [429, '10', JobError::RATE_LIMITED],
            '429 without Retry-After' => [429, null, JobError::RETRYABLE],
            '401' => [401, null, JobError::NEEDS_ATTENTION],
            '403' => [403, null, JobError::NEEDS_ATTENTION],
            '400' => [400, null, JobError::NON_RETRYABLE],
            '404' => [404, null, JobError::NON_RETRYABLE],
            '409' => [409, null, JobError::NON_RETRYABLE],
            '422' => [422, null, JobError::NON_RETRYABLE],
        ];
    }

    /**
     * A status the connector lists as retryable is retried; the listing never makes 401 or 403 retryable.
     *
     * @return void
     */
    public function testConnectorRetryableStatuses()
    {
        $limits = new ConnectorLimits(3, 15, 1, [409, 403]);

        $this->assertSame(JobError::RETRYABLE, ConnectorError::fromHttpStatus(409, 'Busy.', null, $limits)->errorClass());
        $this->assertSame(JobError::NON_RETRYABLE, ConnectorError::fromHttpStatus(404, 'Gone.', null, $limits)->errorClass());
        $this->assertSame(JobError::NEEDS_ATTENTION, ConnectorError::fromHttpStatus(403, 'No.', null, $limits)->errorClass());
        $rateLimited = new ConnectorLimits(3, 15, 1, [429]);
        $this->assertSame(JobError::RATE_LIMITED, ConnectorError::fromHttpStatus(429, 'Wait.', '10', $rateLimited)->errorClass());
    }

    /**
     * A success status is not an error.
     *
     * @return void
     */
    public function testRefusesASuccessStatus()
    {
        $this->expectException(\InvalidArgumentException::class);
        ConnectorError::fromHttpStatus(201, 'Created.');
    }

    /**
     * The fake connector fails as an HTTP response would, with its own retryable statuses.
     *
     * @return void
     */
    public function testFakeConnectorClassifiesItsFailures()
    {
        $connector = new FakeConnector();
        $context = new ExecutionContext(new ConnectorConnection('c1'), 'key-1');

        foreach ([[503, JobError::RETRYABLE], [409, JobError::RETRYABLE], [401, JobError::NEEDS_ATTENTION], [422, JobError::NON_RETRYABLE]] as [$status, $class]) {
            try {
                $connector->execute('create_item', ['name' => 'a', 'status' => $status], $context);
                $this->fail("{$status} did not fail");
            } catch (ConnectorError $error) {
                $this->assertSame($class, $error->errorClass(), "status {$status}");
            }
        }
        try {
            $connector->execute('create_item', ['name' => 'a', 'status' => 429, 'retryAfter' => '5'], $context);
            $this->fail('429 did not fail');
        } catch (ConnectorError $error) {
            $this->assertSame(JobError::RATE_LIMITED, $error->errorClass());
            $this->assertSame('5', $error->retryAfter());
        }
    }

    /**
     * A declared business outcome is a named result, not an error.
     *
     * @return void
     */
    public function testBusinessOutcomeIsAResult()
    {
        $connector = new FakeConnector();
        $context = new ExecutionContext(new ConnectorConnection('c1'), 'key-1');

        $result = $connector->execute('create_item', ['name' => 'a', 'exists' => true], $context);

        $this->assertInstanceOf(OperationResult::class, $result);
        $this->assertTrue($result->isBusinessOutcome());
        $this->assertSame('already_exists', $result->businessOutcome());
        $this->assertSame(['id' => 'item-a'], $result->output());
        $this->assertTrue((new FakeConnector())->operations()[0]->declaresOutcome($result->businessOutcome()));

        $success = $connector->execute('create_item', ['name' => 'b'], $context);
        $this->assertFalse($success->isBusinessOutcome());
        $this->assertNull($success->businessOutcome());
        $this->assertSame([['create_item', ['name' => 'a', 'exists' => true], 'key-1'], ['create_item', ['name' => 'b'], 'key-1']], $connector->calls());
    }
}
