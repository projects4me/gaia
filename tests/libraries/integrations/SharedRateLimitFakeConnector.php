<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\RateLimitScoped;

/**
 * The rate-limited fake connector whose limit is shared by the connections of one `account` (config).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class SharedRateLimitFakeConnector extends RateLimitedFakeConnector implements RateLimitScoped
{
    /**
     * {@inheritdoc}
     */
    public function rateLimitKey(ConnectorConnection $connection): ?string
    {
        $account = $connection->config('account');

        return $account === null ? null : 'fake-account:' . $account;
    }
}
