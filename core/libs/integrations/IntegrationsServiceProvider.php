<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

use Phalcon\Di\DiInterface;
use Phalcon\Di\ServiceProviderInterface;

/**
 * Registers the integration services in the DI (Integrations D-008): the connector registry, built from the app's
 * registry file on first use, and the webhook secrets issued in this request. Code that needs them takes them from
 * the DI, so PHPUnit can put a registry with the fake connectors in its place.
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class IntegrationsServiceProvider implements ServiceProviderInterface
{
    /**
     * {@inheritdoc}
     */
    public function register(DiInterface $di): void
    {
        $di->setShared(ConnectorRegistry::SERVICE, function (): ConnectorRegistry {
            return ConnectorRegistry::fromFile();
        });
        $di->setShared(IssuedHookSecrets::SERVICE, function (): IssuedHookSecrets {
            return new IssuedHookSecrets();
        });
    }
}
