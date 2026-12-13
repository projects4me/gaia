<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Runtime\JobError;
use Gaia\Libraries\Runtime\NeedsAttentionJobError;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\RateLimitedJobError;
use Gaia\Libraries\Runtime\RetryableJobError;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the job error classes: each class's name, the HTTP status mapping and Retry-After in seconds and as
 * an HTTP date.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JobErrorTest extends TestCase
{
    /**
     * Each error class names itself as the attempt records it.
     *
     * @return void
     */
    public function testEachErrorNamesItsClass()
    {
        $this->assertSame('retryable', (new RetryableJobError('timeout'))->errorClass());
        $this->assertSame('rate_limited', (new RateLimitedJobError('slow down', '5'))->errorClass());
        $this->assertSame('non_retryable', (new NonRetryableJobError('bad mapping'))->errorClass());
        $this->assertSame('needs_attention', (new NeedsAttentionJobError('token revoked'))->errorClass());
        $this->assertInstanceOf(\RuntimeException::class, new RetryableJobError('timeout'));
    }

    /**
     * A third party's error status maps to its error class.
     *
     * @dataProvider statuses
     * @param int $status
     * @param string|null $retryAfter
     * @param string $class
     * @return void
     */
    public function testHttpStatusMapsToAClass(int $status, ?string $retryAfter, string $class)
    {
        $error = JobError::fromHttpStatus($status, 'HTTP ' . $status, $retryAfter);

        $this->assertInstanceOf($class, $error);
        $this->assertSame('HTTP ' . $status, $error->getMessage());
        $this->assertSame($status, $error->getCode());
    }

    /**
     * @return array[]
     */
    public static function statuses(): array
    {
        return [
            '500' => [500, null, RetryableJobError::class],
            '503' => [503, '30', RetryableJobError::class],
            '408' => [408, null, RetryableJobError::class],
            '425' => [425, null, RetryableJobError::class],
            '429 with Retry-After' => [429, '30', RateLimitedJobError::class],
            '429 without Retry-After' => [429, null, RetryableJobError::class],
            '429 with an empty Retry-After' => [429, ' ', RetryableJobError::class],
            '400' => [400, null, NonRetryableJobError::class],
            '404' => [404, null, NonRetryableJobError::class],
            '422' => [422, null, NonRetryableJobError::class],
            '409' => [409, null, NonRetryableJobError::class],
            '401' => [401, null, NeedsAttentionJobError::class],
            '403' => [403, null, NeedsAttentionJobError::class],
        ];
    }

    /**
     * A status that is not an error is refused.
     *
     * @return void
     */
    public function testSuccessStatusIsRefused()
    {
        $this->expectException(\InvalidArgumentException::class);
        JobError::fromHttpStatus(200, 'OK');
    }

    /**
     * Retry-After in seconds counts from now; as an HTTP date in any of its three forms it is that date; a date that
     * has passed is now, and anything else cannot be read.
     *
     * @return void
     */
    public function testRetryAfterInSecondsAndAsAnHttpDate()
    {
        $now = new \DateTimeImmutable('1994-11-06 08:40:00', new \DateTimeZone('UTC'));
        $retryAt = function (string $retryAfter) use ($now) {
            $at = (new RateLimitedJobError('slow down', $retryAfter))->retryAt($now);

            return $at === null ? null : $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        };

        $this->assertSame('1994-11-06 08:42:00', $retryAt('120'));
        $this->assertSame('1994-11-06 08:40:00', $retryAt('0'));
        $this->assertSame('1994-11-06 08:49:37', $retryAt('Sun, 06 Nov 1994 08:49:37 GMT'));
        $this->assertSame('1994-11-06 08:49:37', $retryAt('Sunday, 06-Nov-94 08:49:37 GMT'));
        $this->assertSame('1994-11-06 08:49:37', $retryAt('Sun Nov  6 08:49:37 1994'));
        $this->assertSame('1994-11-06 08:40:00', $retryAt('Sun, 06 Nov 1994 08:00:00 GMT'), 'a passed date is now');
        $this->assertNull($retryAt('soon'));
        $this->assertNull($retryAt('-5'));
        $this->assertNull($retryAt('Sun, 06 Nov 1994 25:00:00 GMT'));
        $this->assertSame(
            'Sun, 06 Nov 1994 08:49:37 GMT',
            (new RateLimitedJobError('x', ' Sun, 06 Nov 1994 08:49:37 GMT '))->retryAfter()
        );
    }
}
