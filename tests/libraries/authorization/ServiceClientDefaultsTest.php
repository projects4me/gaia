<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Authorization;

use PHPUnit\Framework\TestCase;
use Gaia\Libraries\Authorization\ServiceClientScopes;

/**
 * Unit tests for the default scopes in config/serviceclients.php: a new `ares` client gets every scope Clio
 * needs (rbac D-088), and every kind can still rotate its own secret.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ServiceClientDefaultsTest extends TestCase
{
    public function testANewAresClientGetsWhatClioNeeds()
    {
        $defaults = $this->scopes()->defaultsFor('ares');

        foreach (['doc.get', 'docaioptout.get', 'agent.get', 'agent.delegate'] as $scope) {
            $this->assertContains($scope, $defaults, "the ares kind's defaults lack $scope");
        }
    }

    public function testTheAresDefaultsAreExactlySearchAndClio()
    {
        // Nothing more: a write scope such as doc.update or agent.update must be a decision of its own.
        $this->assertEqualsCanonicalizing(
            [
                'issue.get', 'issue.update', 'searchpending.get',
                'projectai.get', 'doc.get', 'docaioptout.get', 'agent.get', 'agent.delegate',
                'serviceclient.rotate',
            ],
            $this->scopes()->defaultsFor('ares')
        );
    }

    public function testEveryKindCanRotateItsOwnSecret()
    {
        $scopes = $this->scopes();

        foreach ($scopes->kinds() as $kind) {
            $this->assertContains('serviceclient.rotate', $scopes->defaultsFor($kind), "kind $kind");
        }
    }

    /**
     * The scopes as configured in config/serviceclients.php.
     *
     * @return ServiceClientScopes
     */
    private function scopes()
    {
        $config = require dirname(__DIR__, 3) . '/config/serviceclients.php';
        return new ServiceClientScopes($config['serviceClients']);
    }
}
