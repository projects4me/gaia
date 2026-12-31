<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Issues;

/**
 * The issue priority catalog: the ordered list of priorities an issue can have, each a key (what Issue.priority
 * stores) with its English label. It is the one list the API validates against and the clients read.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Issues
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IssuePriorities
{
    /**
     * The priority an issue gets when none is given.
     */
    public const DEFAULT = 'medium';

    /**
     * Key => label, most urgent first.
     */
    private const LABELS = array(
        'blocker' => 'Blocker',
        'critical' => 'Critical',
        'high' => 'High',
        'medium' => 'Medium',
        'low' => 'Low',
    );

    /**
     * Every priority in order, as key, label and a 1-based sortOrder.
     *
     * @return array[]
     */
    public function all(): array
    {
        $priorities = array();
        $order = 0;
        foreach (self::LABELS as $key => $label) {
            $priorities[] = array('key' => $key, 'label' => $label, 'sortOrder' => ++$order);
        }

        return $priorities;
    }

    /**
     * One priority by its key; null when there is none.
     *
     * @param  string $key
     * @return array|null
     */
    public function find(string $key): ?array
    {
        foreach ($this->all() as $priority) {
            if ($priority['key'] === $key) {
                return $priority;
            }
        }

        return null;
    }

    /**
     * The key for a key or an exact label ("Medium" gives "medium"); null for anything else.
     *
     * @param  mixed $value
     * @return string|null
     */
    public function normalise($value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        if (isset(self::LABELS[$value])) {
            return $value;
        }
        $key = array_search($value, self::LABELS, true);

        return $key === false ? null : (string) $key;
    }
}
