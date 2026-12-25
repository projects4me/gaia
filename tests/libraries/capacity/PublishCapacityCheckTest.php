<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Capacity;

use Gaia\Exception\CapacityRefused;
use Gaia\Libraries\Capacity\CapacityEstimator;
use Gaia\Libraries\Capacity\PublishCapacityCheck;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for PublishCapacityCheck: a fitting draft publishes, one near the limit needs a confirmation (409
 * without), one above the ceiling is refused with its advice (422), and a failing estimator publishes with verdict
 * unknown.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class PublishCapacityCheckTest extends TestCase
{
    public function testAFittingDraftPublishesWithItsEstimate()
    {
        $verdict = $this->check(self::estimate('fits'))->check('wf-1', false, 'user-1');

        $this->assertSame('fits', $verdict['verdict']);
        $this->assertSame(12.5, $verdict['expectedRunsPerDay']);
        $this->assertNull($verdict['confirmedBy']);
    }

    public function testADraftNearTheLimitIsRefusedWithoutAConfirmation()
    {
        try {
            $this->check(self::estimate('near'))->check('wf-1', false, 'user-1');
            $this->fail('A load near the limit was not refused.');
        } catch (CapacityRefused $refusal) {
            $this->assertSame(409, $refusal->getCode());
            $this->assertSame(CapacityRefused::NEAR, $refusal->getError());
            $this->assertSame('near', $refusal->getEstimate()['verdict']);
        }
    }

    public function testADraftNearTheLimitPublishesWhenConfirmedAndRecordsWhoConfirmed()
    {
        $verdict = $this->check(self::estimate('near'))->check('wf-1', true, 'user-1');

        $this->assertSame('near', $verdict['verdict']);
        $this->assertSame('user-1', $verdict['confirmedBy']);
    }

    public function testADraftAboveTheCeilingIsRefusedWithItsAdviceEvenWhenConfirmed()
    {
        try {
            $this->check(self::estimate('exceeds', ['Raise the workers of the internal lane.']))->check('wf-1', true, 'user-1');
            $this->fail('A load above the ceiling was not refused.');
        } catch (CapacityRefused $refusal) {
            $this->assertSame(422, $refusal->getCode());
            $this->assertSame(CapacityRefused::EXCEEDED, $refusal->getError());
            $this->assertStringContainsString('Raise the workers of the internal lane.', $refusal->getMessage());
            $this->assertSame(['Raise the workers of the internal lane.'], $refusal->getEstimate()['advice']);
        }
    }

    public function testAFailingEstimatorPublishesWithVerdictUnknown()
    {
        $verdict = $this->check(new \RuntimeException('No calibration table.'))->check('wf-1', false, 'user-1');

        $this->assertSame(['verdict' => 'unknown', 'error' => 'The capacity estimate failed.', 'confirmedBy' => null], $verdict);
    }

    public function testTheRefusalAnswersWithTheEstimateInItsMeta()
    {
        $estimate = self::estimate('near');
        $response = CapacityRefused::near($estimate)->toResponse(new \Phalcon\Http\Response());

        $this->assertSame(409, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        $this->assertSame(CapacityRefused::NEAR, $body['error']);
        $this->assertStringContainsString('confirmLoad', $body['error_description']);
        $this->assertEquals($estimate, $body['meta']['capacity']);

        $exceeded = CapacityRefused::exceeds(self::estimate('exceeds', ['Lower the schedule.']))->toResponse(new \Phalcon\Http\Response());
        $this->assertSame(422, $exceeded->getStatusCode());
        $this->assertSame(CapacityRefused::EXCEEDED, json_decode((string) $exceeded->getContent(), true)['error']);
    }

    /**
     * @param string $verdict
     * @param string[] $advice
     * @return array
     */
    private static function estimate(string $verdict, array $advice = []): array
    {
        return [
            'expectedRunsPerDay' => 12.5,
            'peak' => ['hour' => 9, 'runs' => 3.5],
            'lanes' => ['internal' => ['secondsAtPeak' => 30.0, 'percentOfCapacity' => 81.0]],
            'quotas' => [],
            'dbWritesPerDay' => 25.0,
            'dbWritePercent' => null,
            'verdict' => $verdict,
            'advice' => $advice,
            'notes' => [],
        ];
    }

    /**
     * @param array|\Throwable $result What the estimator returns or throws
     * @return PublishCapacityCheck
     */
    private function check($result): PublishCapacityCheck
    {
        return new PublishCapacityCheck(new class ($result) extends CapacityEstimator {
            private $result;

            public function __construct($result)
            {
                $this->result = $result;
            }

            public function estimate(string $workflowId, ?string $versionId, ?\DateTimeImmutable $now = null): array
            {
                if ($this->result instanceof \Throwable) {
                    throw $this->result;
                }
                if ($versionId !== null) {
                    throw new \LogicException('A publish estimates the draft.');
                }

                return $this->result;
            }
        });
    }
}
