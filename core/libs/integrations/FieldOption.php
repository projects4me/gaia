<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * One value a remote accepts for an operation's input field, with the label the workflow editor shows for it
 * (ProvidesFieldOptions, Integrations D-025), such as a Jira issue type's id and name.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class FieldOption
{
    private string $value;
    private string $label;

    /**
     * @param string $value What the input field takes
     * @param string $label What the editor shows for it
     * @throws \InvalidArgumentException When the value or label is empty, or the value has surrounding whitespace
     */
    public function __construct(string $value, string $label)
    {
        if (trim($value) === '' || trim($label) === '') {
            throw new \InvalidArgumentException('A field option needs a non-empty value and label.');
        }
        if ($value !== trim($value)) {
            throw new \InvalidArgumentException('A field option value must not have surrounding whitespace.');
        }
        $this->value = $value;
        $this->label = $label;
    }

    /**
     * @return string
     */
    public function value(): string
    {
        return $this->value;
    }

    /**
     * @return string
     */
    public function label(): string
    {
        return $this->label;
    }
}
