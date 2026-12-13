<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Runtime\JobRedactor;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for JobRedactor: the secrets in the jobs and attempts of a JSON:API document are masked, the rest is left
 * as it is.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JobRedactorTest extends TestCase
{
    /**
     * A job's payload has the values of deny-listed keys masked at any depth, and its last error and its included
     * attempts' errors have the secrets in their text masked.
     *
     * @return void
     */
    public function testMasksAJobAndItsIncludedAttempts()
    {
        $document = (new JobRedactor())->document([
            'data' => [
                'type' => 'job',
                'id' => 'j1',
                'attributes' => [
                    'payload' => '{"issueId":"i1","apiKey":"sk-1","nested":{"password":"p","token":"t"},"keyword":"k"}',
                    'lastError' => 'call failed with token=abc and Bearer xyz',
                    'kind' => 'api.test',
                ],
            ],
            'included' => [
                ['type' => 'jobattempt', 'id' => 'a1', 'attributes' => ['error' => 'secret=s3 refused']],
                ['type' => 'user', 'id' => 'u1', 'attributes' => ['error' => 'secret=kept']],
            ],
            'meta' => ['count' => 1],
        ]);

        $this->assertSame(
            '{"issueId":"i1","apiKey":"[REDACTED]","nested":{"password":"[REDACTED]","token":"[REDACTED]"},"keyword":"k"}',
            $document['data']['attributes']['payload']
        );
        $this->assertSame(
            'call failed with token=[REDACTED] and Bearer [REDACTED]',
            $document['data']['attributes']['lastError']
        );
        $this->assertSame('api.test', $document['data']['attributes']['kind']);
        $this->assertSame('secret=[REDACTED] refused', $document['included'][0]['attributes']['error']);
        $this->assertSame('secret=kept', $document['included'][1]['attributes']['error'], 'other types are left alone');
        $this->assertSame(['count' => 1], $document['meta']);
    }

    /**
     * A list's jobs are masked whatever the case of their type; empty, missing and non-JSON payloads are handled.
     *
     * @return void
     */
    public function testMasksAListAndOddPayloads()
    {
        $document = (new JobRedactor())->document([
            'data' => [
                ['type' => 'Job', 'id' => 'j1', 'attributes' => ['payload' => '{}', 'lastError' => null]],
                ['type' => 'Job', 'id' => 'j2', 'attributes' => ['payload' => 'token=abc']],
                ['type' => 'Job', 'id' => 'j3', 'attributes' => ['payload' => null]],
            ],
        ]);

        $this->assertSame('{}', $document['data'][0]['attributes']['payload']);
        $this->assertNull($document['data'][0]['attributes']['lastError']);
        $this->assertSame('token=[REDACTED]', $document['data'][1]['attributes']['payload']);
        $this->assertNull($document['data'][2]['attributes']['payload']);
    }

    /**
     * An error response passes through untouched.
     *
     * @return void
     */
    public function testLeavesAnErrorDocumentAlone()
    {
        $error = ['error' => ['code' => 404, 'message' => 'not found']];

        $this->assertSame($error, (new JobRedactor())->document($error));
    }
}
