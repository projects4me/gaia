<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Meta;

/**
 * The configured numbers a view's SQL is built with. A view model names its settings class in its metadata
 * (`viewSettings`); the migration fills each `{{name}}` in the model's `viewSql` with the value of that name, so
 * a view can apply configured limits (PP-013) while staying a plain view. The values are read at every migrate,
 * which rebuilds every view. The migration creates the class with no arguments, so it reads its own configuration.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Meta
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface ViewSettings
{
    /**
     * @return int[] The values by placeholder name
     */
    public function values(): array;
}
