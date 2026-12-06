<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Docs;

/**
 * Decides whether a project's Docs AI limits (Projectai) allow one more Docassist request from a user (Docs D-008).
 *
 * The limits are checked in the order user_rate, project_rate, user_budget, project_budget; the first one hit is the
 * answer, and an empty limit is skipped. A rate counts the requests people made in the rolling last hour (rejected and
 * proactive ones not counted), and a proactive run is checked against the budgets only; a budget sums the cost of
 * the current calendar month, UTC. A limit is hit when the usage has reached it,
 * so a limit of 0 refuses every request. The project's lock is taken before counting and holds until the caller's
 * transaction ends, so two requests at once cannot both take the last free slot. A budget stays soft by the requests
 * in flight: their cost is only known when they finish.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Docs
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocassistLimits
{
    const USER_RATE = 'user_rate';
    const PROJECT_RATE = 'project_rate';
    const USER_BUDGET = 'user_budget';
    const PROJECT_BUDGET = 'project_budget';

    /**
     * Each reason code, in checking order, with the Projectai field that holds its limit.
     */
    const LIMITS = [
        self::USER_RATE => 'userRequestsPerHour',
        self::PROJECT_RATE => 'projectRequestsPerHour',
        self::USER_BUDGET => 'userBudgetUsd',
        self::PROJECT_BUDGET => 'projectBudgetUsd',
    ];

    /**
     * What each limit is, for the refusal message.
     */
    const DESCRIPTIONS = [
        self::USER_RATE => 'your requests per hour in this project',
        self::PROJECT_RATE => 'the project\'s requests per hour',
        self::USER_BUDGET => 'your AI budget in USD this month in this project',
        self::PROJECT_BUDGET => 'the project\'s AI budget in USD this month',
    ];

    /**
     * @var DocassistUsage
     */
    private $usage;

    /**
     * @param DocassistUsage|null $usage
     */
    public function __construct(?DocassistUsage $usage = null)
    {
        $this->usage = $usage ?: new DocassistUsage();
    }

    /**
     * The first limit the request would go over, or null when it is allowed. Call it inside the transaction that
     * saves the request.
     *
     * @param  object             $settings  The project's Projectai row (projectId and the four limit fields)
     * @param  string             $userId    The requesting user
     * @param  \DateTimeImmutable $now
     * @param  bool               $rated     Whether the rate limits apply (false for a proactive run)
     * @return array|null ['reason' => code, 'limit' => the limit's value]
     */
    public function check($settings, string $userId, \DateTimeImmutable $now, bool $rated = true)
    {
        $limits = [];
        foreach (self::LIMITS as $reason => $field) {
            if (!$rated && ($reason === self::USER_RATE || $reason === self::PROJECT_RATE)) {
                continue;
            }
            $value = $settings->$field ?? null;
            if ($value !== null && is_numeric(trim((string) $value)) && (float) $value >= 0) {
                $limits[$reason] = $reason === self::USER_RATE || $reason === self::PROJECT_RATE ? (int) $value : (float) $value;
            }
        }
        if (!$limits) {
            return null;
        }

        $projectId = (string) $settings->projectId;
        $this->usage->lock($projectId);
        $hourAgo = $now->modify('-1 hour');
        $monthStart = $now->setTimezone(new \DateTimeZone('UTC'))->modify('first day of this month')->setTime(0, 0, 0);
        foreach ($limits as $reason => $limit) {
            if ($this->used($reason, $projectId, $userId, $hourAgo, $monthStart) >= $limit) {
                return ['reason' => $reason, 'limit' => $limit];
            }
        }
        return null;
    }

    /**
     * A sentence naming the limit hit, for the refusal.
     *
     * @param  array $hit As check() returns it
     * @return string
     */
    public static function describe(array $hit)
    {
        $what = self::DESCRIPTIONS[$hit['reason']] ?? 'a limit';
        return $hit['reason'] . ': the request is over ' . $what . ' (limit ' . $hit['limit'] . ').';
    }

    /**
     * @param  string             $reason
     * @param  string             $projectId
     * @param  string             $userId
     * @param  \DateTimeImmutable $hourAgo
     * @param  \DateTimeImmutable $monthStart
     * @return int|float
     */
    private function used($reason, $projectId, $userId, \DateTimeImmutable $hourAgo, \DateTimeImmutable $monthStart)
    {
        switch ($reason) {
            case self::USER_RATE:
                return $this->usage->requestsSince($projectId, $userId, $hourAgo);
            case self::PROJECT_RATE:
                return $this->usage->requestsSince($projectId, null, $hourAgo);
            case self::USER_BUDGET:
                return $this->usage->costSince($projectId, $userId, $monthStart);
            default:
                return $this->usage->costSince($projectId, null, $monthStart);
        }
    }
}
