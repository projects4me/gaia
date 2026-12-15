<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform;

/**
 * One group of catalog functions (Logic, String, ...), in its own
 * `core/libs/transform/functions/<Group>Functions.php` so TransformCatalog
 * finds it by convention (Transform D-005). The group's name is its catalog
 * file and conformance fixture name: `tests/fixtures/transform/catalog/<name>.json`
 * and `tests/fixtures/transform/<name>.json`.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface FunctionGroup
{
    /**
     * @return string The group's name in lower case, e.g. `logic`
     */
    public function name(): string;

    /**
     * @return FunctionDefinition[]
     */
    public function definitions(): array;
}
