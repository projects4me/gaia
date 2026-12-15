<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * Which events have an integration payload builder (Integrations D-002).
 * Builders for other resources are added with the connectors that need them.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class PayloadBuilders
{
    /**
     * Event name => builder class.
     *
     * @var array
     */
    public const EVENTS = [
        'milestone.completed' => MilestonePayloadBuilder::class,
        'issue.created' => IssuePayloadBuilder::class,
        'issue.modified' => IssuePayloadBuilder::class,
    ];

    /**
     * The builder of an event about a model, or null when the event has none
     * or is not about that model.
     *
     * @param  string $eventName
     * @param  string $model     Model name, e.g. `Issue`.
     * @return PayloadBuilder|null
     */
    public function forEvent(string $eventName, string $model): ?PayloadBuilder
    {
        if (!isset(self::EVENTS[$eventName])) {
            return null;
        }
        $class = self::EVENTS[$eventName];
        $builder = new $class();

        return $builder->resourceType() === $model ? $builder : null;
    }

    /**
     * One instance of every builder.
     *
     * @return PayloadBuilder[]
     */
    public function all(): array
    {
        $builders = [];
        foreach (array_unique(array_values(self::EVENTS)) as $class) {
            $builders[] = new $class();
        }

        return $builders;
    }
}
