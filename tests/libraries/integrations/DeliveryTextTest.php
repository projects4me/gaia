<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\Execution\DeliveryText;
use Gaia\Libraries\Integrations\Execution\ExecuteRequest;
use Gaia\Libraries\Integrations\OperationResult;
use Gaia\Libraries\Integrations\RemoteResponse;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for what a delivery keeps (Integrations D-006): DeliveryText masking and capping, the remote response a
 * result or error carries, and reading a job payload.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DeliveryTextTest extends TestCase
{
    public function testMasksTheConnectionSecretsWhereverTheyAppear()
    {
        $text = new DeliveryText(['s3cret-value', 's3cret-value-long', '']);

        $this->assertSame(
            'refused s3cret? no: [REDACTED] and [REDACTED]',
            $text->mask('refused s3cret? no: s3cret-value-long and s3cret-value')
        );
    }

    public function testMasksASecretTheJsonBodyEscapes()
    {
        $text = new DeliveryText(['a/b"é']);

        $masked = $text->mask((string) json_encode(['detail' => 'bad a/b"é']));

        $this->assertStringNotContainsString('a\\/b', $masked);
        $this->assertStringNotContainsString('\\u00e9', $masked);
        $this->assertStringContainsString('[REDACTED]', $masked);
    }

    public function testMasksSensitiveJsonKeysAndCredentialsInText()
    {
        $text = new DeliveryText([]);

        $this->assertSame('{"id":"1","access_token":"[REDACTED]"}', $text->mask('{"id":"1","access_token":"abc"}'));
        $this->assertSame('auth Bearer [REDACTED] failed', $text->mask('auth Bearer abc.def failed'));
        $this->assertNull($text->mask(''));
        $this->assertNull($text->mask(null));
    }

    public function testCapsTheText()
    {
        $masked = (new DeliveryText([]))->mask(str_repeat('é', DeliveryText::MAX_BYTES));

        $this->assertLessThanOrEqual(DeliveryText::MAX_BYTES + strlen(DeliveryText::TRUNCATED), strlen($masked));
        $this->assertStringEndsWith(DeliveryText::TRUNCATED, $masked);
        $this->assertTrue(mb_check_encoding($masked, 'UTF-8'));
    }

    public function testAResultOrErrorCarriesTheRemoteResponse()
    {
        $response = new RemoteResponse(201, ' req-1 ', '{}');
        $result = OperationResult::success(['id' => 'x']);

        $this->assertNull($result->response());
        $this->assertSame('req-1', $result->withResponse($response)->response()->requestId());
        $this->assertSame(503, ConnectorError::fromHttpStatus(503, 'down')->response()->httpStatus());
        $this->assertNull(ConnectorError::retryable('reset')->response());
        $this->assertSame($response, ConnectorError::retryable('reset')->withResponse($response)->response());
    }

    public function testAPayloadWithoutACallIsRefused()
    {
        $this->expectException(NonRetryableJobError::class);

        ExecuteRequest::fromPayload(['connectionId' => 'c-1', 'input' => []]);
    }
}
