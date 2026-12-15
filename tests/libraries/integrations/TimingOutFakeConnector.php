<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ExecutionContext;
use Gaia\Libraries\Integrations\Http\HttpTimeoutError;
use Gaia\Libraries\Integrations\OperationResult;

/**
 * The fake connector whose every call runs out of time, as a real connector reports it: a retryable connector error
 * caused by the guarded HTTP client's timeout.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TimingOutFakeConnector extends FakeConnector
{
    /**
     * {@inheritdoc}
     */
    public function execute(string $operation, array $input, ExecutionContext $context): OperationResult
    {
        throw ConnectorError::retryable('Fake system could not be reached.', new HttpTimeoutError('The call timed out.'));
    }
}
