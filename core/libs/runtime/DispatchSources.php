<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * The dispatcher lane's sources, dispatched one after the other: each takes up to a batch, so a busy outbox never
 * keeps the inbox waiting for more than one batch, nor the other way round.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DispatchSources implements DispatchSource
{
    /**
     * @var DispatchSource[]
     */
    private $sources;

    /**
     * @param DispatchSource[] $sources
     */
    public function __construct(array $sources)
    {
        $this->sources = (function (DispatchSource ...$sources) {
            return $sources;
        })(...array_values($sources));
    }

    /**
     * {@inheritdoc}
     */
    public function dispatchBatch(int $batch): int
    {
        $dispatched = 0;
        foreach ($this->sources as $source) {
            $dispatched += $source->dispatchBatch($batch);
        }

        return $dispatched;
    }
}
