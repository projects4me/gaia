<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ExecutionContext;
use Gaia\Libraries\Integrations\OperationResult;
use Gaia\Libraries\Integrations\RemoteResponse;

/**
 * The fake connector reporting what the remote system answered: status 200, a request id, and a body that echoes the
 * connection's token, for the delivery excerpt's masking.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RespondingFakeConnector extends FakeConnector
{
    /**
     * {@inheritdoc}
     */
    public function execute(string $operation, array $input, ExecutionContext $context): OperationResult
    {
        $body = json_encode(['id' => 'x', 'echo' => 'sent ' . $context->connection()->secret('token')]);
        if (!empty($input['echoFailure'])) {
            // A remote that echoes the credential in its error, with an over-long request id.
            throw ConnectorError::nonRetryable('refused token ' . $context->connection()->secret('token'), null, 400)
                ->withResponse(new RemoteResponse(400, str_repeat('r', 1000), $body));
        }

        return parent::execute($operation, $input, $context)->withResponse(new RemoteResponse(200, 'req-42', $body));
    }
}
