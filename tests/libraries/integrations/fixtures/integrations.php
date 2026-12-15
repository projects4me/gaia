<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * A connector registry for the tests: the fake connector in two versions.
 */

return [
    'fake' => [
        '2' => Gaia\Tests\Libraries\Integrations\FakeConnectorV2::class,
        '1' => Gaia\Tests\Libraries\Integrations\FakeConnector::class,
    ],
];
