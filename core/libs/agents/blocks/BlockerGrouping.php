<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

/**
 * Decides which blocks of one signature share a blocker issue (Agent runtime D-005), from the signature's unresolved
 * blocks reported within the window and the open issue already recorded as its blocker:
 *
 * - with a recorded blocker, every candidate that has no blocker, or has that one, joins it (one block is enough);
 * - without one, the candidates that have no open blocker, when on two or more different issues, need a new blocker
 *   issue, in the project of the issue blocked first; they all join it (a candidate already waiting for another
 *   open blocker keeps it);
 * - otherwise nothing happens.
 *
 * The blocker issue itself is never one of the blocked issues.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class BlockerGrouping
{
    /**
     * @param  array[]     $candidates Each: id, issueId, blockerIssueId (its open blocker; null or empty when it has
     *                                 none) and firstBlockedAt.
     * @param  string|null $recordedBlockerId The open issue recorded as the signature's blocker; null when there is none.
     * @return array|null blockerIssueId (null: create one), firstIssueId (the issue blocked first) and members (the
     *                    candidates that join); null when no block joins a blocker
     */
    public function decide(array $candidates, ?string $recordedBlockerId): ?array
    {
        $recorded = (string) $recordedBlockerId;
        if ($recorded !== '') {
            $members = array_values(array_filter($candidates, function (array $block) use ($recorded) {
                $blocker = (string) ($block['blockerIssueId'] ?? '');
                return (string) $block['issueId'] !== $recorded && ($blocker === '' || $blocker === $recorded);
            }));

            return $members === [] ? null : $this->plan($recorded, $members);
        }

        $free = array_values(array_filter($candidates, function (array $block) {
            return (string) ($block['blockerIssueId'] ?? '') === '';
        }));
        $issues = array_unique(array_map(function (array $block) {
            return (string) $block['issueId'];
        }, $free));
        if (count($issues) < 2) {
            return null;
        }

        return $this->plan(null, $free);
    }

    /**
     * @param  string|null $blockerIssueId
     * @param  array[]     $members
     * @return array
     */
    private function plan(?string $blockerIssueId, array $members): array
    {
        usort($members, function (array $a, array $b) {
            return strcmp((string) $a['firstBlockedAt'], (string) $b['firstBlockedAt']);
        });

        return [
            'blockerIssueId' => $blockerIssueId,
            'firstIssueId' => (string) $members[0]['issueId'],
            'members' => $members,
        ];
    }
}
