<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Runtime\JobFailure;
use Gaia\Libraries\Runtime\JobFailurePolicy;
use Gaia\Libraries\Runtime\NeedsAttentionJobError;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\RateLimitedJobError;
use Gaia\Libraries\Runtime\RetryableJobError;
use Gaia\Libraries\Runtime\RuntimeConfig;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for JobFailurePolicy: what each error class does to a job, the backoff's bounds, Retry-After, attempts
 * running out and the retry window.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JobFailurePolicyTest extends TestCase
{
    /**
     * @var \DateTimeImmutable
     */
    private $now;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-12-13 12:00:00', new \DateTimeZone('UTC'));
    }

    /**
     * A retryable error queues the job again within the backoff, counted as an attempt.
     *
     * @return void
     */
    public function testRetryableErrorQueuesTheJobAgain()
    {
        $failure = $this->policy('max')->decide(
            'test.job',
            1,
            8,
            $this->now,
            $this->now,
            new RetryableJobError('timeout')
        );

        $this->assertSame(JobFailure::QUEUED, $failure->status());
        $this->assertFalse($failure->isDead());
        $this->assertTrue($failure->counted());
        $this->assertSame('failed', $failure->outcome());
        $this->assertSame('retryable', $failure->errorClass());
        $this->assertSame('timeout', $failure->error());
        $this->assertSame(2.0, $this->secondsFromNow($failure));
    }

    /**
     * Any Throwable that is not a JobError is retryable, and keeps its class in the message.
     *
     * @return void
     */
    public function testOtherThrowablesAreRetryable()
    {
        $failure = $this->policy('max')->decide('test.job', 2, 8, $this->now, $this->now, new \TypeError('bad arg'));

        $this->assertSame(JobFailure::QUEUED, $failure->status());
        $this->assertSame('retryable', $failure->errorClass());
        $this->assertSame('TypeError: bad arg', $failure->error());
        $this->assertSame(4.0, $this->secondsFromNow($failure));
    }

    /**
     * Not retryable and needing attention are dead at once, whatever attempts are left.
     *
     * @return void
     */
    public function testNonRetryableAndNeedsAttentionAreDeadAtOnce()
    {
        $policy = $this->policy('max');
        $mapping = $policy->decide('test.job', 1, 8, $this->now, $this->now, new NonRetryableJobError('bad mapping'));
        $auth = $policy->decide('test.job', 1, 8, $this->now, $this->now, new NeedsAttentionJobError('401'));

        $this->assertTrue($mapping->isDead());
        $this->assertNull($mapping->dueAt());
        $this->assertSame('non_retryable', $mapping->errorClass());
        $this->assertSame('bad mapping', $mapping->error());
        $this->assertTrue($auth->isDead());
        $this->assertSame('needs_attention', $auth->errorClass());
    }

    /**
     * A job's own backoffs (from its payload) replace the kind's base and ceiling.
     *
     * @return void
     */
    public function testAJobsOwnBackoffsApplyOverTheKindsSettings()
    {
        $error = new RetryableJobError('503');
        $own = ['baseSeconds' => 5, 'maxBackoffSeconds' => 12];
        $ceilings = [1 => 5.0, 2 => 10.0, 3 => 12.0];
        foreach ($ceilings as $attempt => $ceiling) {
            $failure = $this->policy('max')->decide('test.job', $attempt, 100, $this->now, $this->now, $error, $own);
            $this->assertSame($ceiling, $this->secondsFromNow($failure), "ceiling after attempt {$attempt}");
        }
    }

    /**
     * The backoff is full jitter: between 0 and base × factor^(attempt − 1), never above the 15 minute ceiling.
     *
     * @return void
     */
    public function testBackoffBounds()
    {
        $error = new RetryableJobError('503');
        $ceilings = [1 => 2.0, 2 => 4.0, 3 => 8.0, 9 => 512.0, 10 => 900.0, 50 => 900.0];
        foreach ($ceilings as $attempt => $ceiling) {
            $highest = $this->policy('max')->decide('test.job', $attempt, 100, $this->now, $this->now, $error);
            $lowest = $this->policy('zero')->decide('test.job', $attempt, 100, $this->now, $this->now, $error);

            $this->assertSame($ceiling, $this->secondsFromNow($highest), "ceiling after attempt {$attempt}");
            $this->assertSame(0.0, $this->secondsFromNow($lowest), "floor after attempt {$attempt}");
        }

        $asked = [];
        $policy = new JobFailurePolicy(new RuntimeConfig(), function (int $max) use (&$asked) {
            $asked[] = $max;

            return $max * 10;
        });
        $this->assertSame(8.0, $this->secondsFromNow($policy->decide(
            'test.job',
            3,
            8,
            $this->now,
            $this->now,
            $error
        )));
        $this->assertSame([8000], $asked, 'the jitter is drawn in milliseconds and kept within the ceiling');

        $real = (new JobFailurePolicy(new RuntimeConfig()))->decide('test.job', 3, 8, $this->now, $this->now, $error);
        $this->assertGreaterThanOrEqual(0.0, $this->secondsFromNow($real));
        $this->assertLessThanOrEqual(8.0, $this->secondsFromNow($real));
    }

    /**
     * The numbers come from the configuration, with the kind's overrides.
     *
     * @return void
     */
    public function testRetryNumbersComeFromConfigurationByKind()
    {
        $config = new RuntimeConfig(['retry' => [
            'baseSeconds' => 10,
            'factor' => 3,
            'maxBackoffSeconds' => 60,
            'byKind' => ['integration.poll' => ['baseSeconds' => 1, 'factor' => 1.5]],
        ]]);
        $policy = new JobFailurePolicy($config, function (int $max) {
            return $max;
        });
        $error = new RetryableJobError('503');

        $this->assertSame(30.0, $this->secondsFromNow($policy->decide(
            'test.job',
            2,
            8,
            $this->now,
            $this->now,
            $error
        )));
        $this->assertSame(60.0, $this->secondsFromNow($policy->decide(
            'test.job',
            5,
            8,
            $this->now,
            $this->now,
            $error
        )));
        $this->assertSame(
            2.25,
            $this->secondsFromNow($policy->decide('integration.poll', 3, 8, $this->now, $this->now, $error))
        );
    }

    /**
     * The attempt that uses the job's last attempt makes it dead, keeping the error.
     *
     * @return void
     */
    public function testAttemptsExhausted()
    {
        $error = new RetryableJobError('still down');
        $before = $this->policy('max')->decide('test.job', 7, 8, $this->now, $this->now, $error);
        $last = $this->policy('max')->decide('test.job', 8, 8, $this->now, $this->now, $error);

        $this->assertSame(JobFailure::QUEUED, $before->status());
        $this->assertTrue($last->isDead());
        $this->assertTrue($last->counted());
        $this->assertSame('still down', $last->error());
        $this->assertSame('retryable', $last->errorClass());
    }

    /**
     * A retry that would fall more than 24 hours after the first attempt makes the job dead, attempts left or not.
     *
     * @return void
     */
    public function testTwentyFourHourWindow()
    {
        $error = new RetryableJobError('still down');
        $policy = $this->policy('max');
        $inside = $policy->decide('test.job', 3, 100, $this->now->modify('-86390 seconds'), $this->now, $error);
        $outside = $policy->decide('test.job', 3, 100, $this->now->modify('-86395 seconds'), $this->now, $error);
        $jitteredInside = $this->policy('zero')->decide(
            'test.job',
            3,
            100,
            $this->now->modify('-86400 seconds'),
            $this->now,
            $error
        );

        $this->assertSame(JobFailure::QUEUED, $inside->status(), 'retry at 86398 s');
        $this->assertTrue($outside->isDead(), 'retry at 86403 s');
        $this->assertSame(JobFailure::QUEUED, $jitteredInside->status(), 'a retry right now is still inside');

        $short = new JobFailurePolicy(new RuntimeConfig(['retry' => ['windowSeconds' => 60]]), function () {
            return 0;
        });
        $this->assertTrue($short->decide(
            'test.job',
            1,
            8,
            $this->now->modify('-61 seconds'),
            $this->now,
            $error
        )->isDead());
    }

    /**
     * Rate limited: queued when Retry-After says, in seconds or as a date, but never sooner than the backoff base; not
     * counted, even on the last attempt; dead only when Retry-After is past the window.
     *
     * @return void
     */
    public function testRateLimitedFollowsRetryAfterAndIsNotCounted()
    {
        $policy = $this->policy('max');
        $seconds = $policy->decide('test.job', 8, 8, $this->now, $this->now, new RateLimitedJobError('429', '90'));
        $date = $policy->decide(
            'test.job',
            1,
            8,
            $this->now,
            $this->now,
            new RateLimitedJobError('429', 'Sun, 13 Dec 2026 12:30:00 GMT')
        );
        $tooLate = $policy->decide('test.job', 1, 8, $this->now, $this->now, new RateLimitedJobError('429', '90000'));
        $now = $policy->decide('test.job', 1, 8, $this->now, $this->now, new RateLimitedJobError('429', '0'));

        $this->assertSame(JobFailure::QUEUED, $seconds->status());
        $this->assertSame(90.0, $this->secondsFromNow($seconds));
        $this->assertFalse($seconds->counted());
        $this->assertSame('rate_limited', $seconds->outcome());
        $this->assertSame('rate_limited', $seconds->errorClass());
        $this->assertSame(1800.0, $this->secondsFromNow($date));
        $this->assertTrue($tooLate->isDead());
        $this->assertFalse($tooLate->counted());
        $this->assertSame(2.0, $this->secondsFromNow($now), 'Retry-After: 0 waits the backoff base, so it cannot spin');
        $this->assertFalse($now->counted());
    }

    /**
     * A Retry-After that cannot be read is retried like a retryable error.
     *
     * @return void
     */
    public function testUnreadableRetryAfterIsRetryable()
    {
        $failure = $this->policy('max')->decide(
            'test.job',
            1,
            8,
            $this->now,
            $this->now,
            new RateLimitedJobError('429', 'later')
        );

        $this->assertSame('retryable', $failure->errorClass());
        $this->assertTrue($failure->counted());
        $this->assertSame(2.0, $this->secondsFromNow($failure));
    }

    /**
     * The message is cut to 8 KB without splitting a character, bytes that are not UTF-8 are replaced and NUL bytes
     * (refused by Postgres text) are removed.
     *
     * @return void
     */
    public function testMessageIsCutTo8Kb()
    {
        $long = $this->policy('max')->decide(
            'test.job',
            1,
            8,
            $this->now,
            $this->now,
            new NonRetryableJobError('a' . str_repeat('é', 5000))
        );
        $binary = $this->policy('max')->decide(
            'test.job',
            1,
            8,
            $this->now,
            $this->now,
            new NonRetryableJobError("x\xB1y")
        );
        $empty = $this->policy('max')->decide('test.job', 1, 8, $this->now, $this->now, new NonRetryableJobError(''));
        $nul = $this->policy('max')->decide('test.job', 1, 8, $this->now, $this->now, new NonRetryableJobError("a\0b"));

        $this->assertSame(8191, strlen($long->error()));
        $this->assertTrue(mb_check_encoding($long->error(), 'UTF-8'));
        $this->assertTrue(mb_check_encoding($binary->error(), 'UTF-8'));
        $this->assertSame(NonRetryableJobError::class, $empty->error());
        $this->assertSame('ab', $nul->error());
    }

    /**
     * A policy whose jitter always draws the ceiling ('max') or 0 ('zero').
     *
     * @param string $draw
     * @return JobFailurePolicy
     */
    private function policy(string $draw): JobFailurePolicy
    {
        return new JobFailurePolicy(new RuntimeConfig(), function (int $max) use ($draw) {
            return $draw === 'max' ? $max : 0;
        });
    }

    /**
     * @param JobFailure $failure
     * @return float Seconds from now to the job's next run
     */
    private function secondsFromNow(JobFailure $failure): float
    {
        $this->assertNotNull($failure->dueAt());

        return round(((float) $failure->dueAt()->format('U.u')) - ((float) $this->now->format('U.u')), 3);
    }
}
