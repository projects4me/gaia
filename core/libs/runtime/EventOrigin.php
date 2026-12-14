<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * Who caused an event (PP-001): a person's request, a workflow run, a
 * connection or a schedule's slot, plus the chain of runs that led to it and its depth, so the
 * runtime can stop loops. Immutable; stored as the outbox row's `origin` JSON.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class EventOrigin
{
    public const TYPE_PERSON = 'person';
    public const TYPE_RUN = 'run';
    public const TYPE_CONNECTION = 'connection';
    public const TYPE_SCHEDULE = 'schedule';

    public const TYPES = [self::TYPE_PERSON, self::TYPE_RUN, self::TYPE_CONNECTION, self::TYPE_SCHEDULE];

    /**
     * @var string
     */
    private $type;

    /**
     * @var string
     */
    private $id;

    /**
     * @var string[]
     */
    private $chain;

    /**
     * @var int
     */
    private $depth;

    /**
     * @param  string   $type  One of TYPES.
     * @param  string   $id    The person's user id, the run id, the connection id or the schedule's name.
     * @param  string[] $chain The run ids that led to the event, oldest first.
     * @param  int      $depth How many runs deep the event is; 0 for a person's write.
     * @throws \InvalidArgumentException when a value is out of shape
     */
    public function __construct(string $type, string $id, array $chain = [], int $depth = 0)
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException("Unknown event origin type '{$type}'.");
        }
        if ($id === '') {
            throw new \InvalidArgumentException('An event origin needs an id.');
        }
        foreach ($chain as $runId) {
            if (!is_string($runId) || $runId === '') {
                throw new \InvalidArgumentException('An event origin chain holds run ids only.');
            }
        }
        if ($depth < 0) {
            throw new \InvalidArgumentException('An event origin depth cannot be negative.');
        }

        $this->type = $type;
        $this->id = $id;
        $this->chain = array_values($chain);
        $this->depth = $depth;
    }

    /**
     * A person's request caused the event.
     *
     * @param  string $userId
     * @return self
     */
    public static function person(string $userId): self
    {
        return new self(self::TYPE_PERSON, $userId);
    }

    /**
     * A schedule's slot caused the event.
     * @param  string $scheduleName
     * @return self
     */
    public static function schedule(string $scheduleName): self
    {
        return new self(self::TYPE_SCHEDULE, $scheduleName);
    }

    /**
     * @return string
     */
    public function type(): string
    {
        return $this->type;
    }

    /**
     * @return string
     */
    public function id(): string
    {
        return $this->id;
    }

    /**
     * @return string[]
     */
    public function chain(): array
    {
        return $this->chain;
    }

    /**
     * @return int
     */
    public function depth(): int
    {
        return $this->depth;
    }

    /**
     * The origin in its stored shape.
     *
     * @return array{type: string, id: string, chain: string[], depth: int}
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'id' => $this->id,
            'chain' => $this->chain,
            'depth' => $this->depth,
        ];
    }
}
