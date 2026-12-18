<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorLimits;
use Gaia\Libraries\Integrations\RateLimit;

/**
 * The fake connector with a remote limit of 2 calls per minute per connection.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RateLimitedFakeConnector extends FakeConnector
{
    /**
     * {@inheritdoc}
     */
    public function limits(): ConnectorLimits
    {
        return parent::limits()->withRateLimit(new RateLimit(2, 60));
    }
}
