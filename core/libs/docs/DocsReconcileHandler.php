<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Docs;

/**
 * The docs.reconcile work (Docs D-010), called by DocsReconcileJobHandler: applies version retention doc by
 * doc and removes orphan states until the deadline. Thinning is safe to
 * repeat and docs already thinned are not selected again, so no progress is
 * stored; the next tick finds the work left.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Docs
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocsReconcileHandler
{
    public const BATCH = 50;
    public const ORPHAN_AGE_SECONDS = 3600;

    /**
     * @var DocversionStore
     */
    private $store;

    /**
     * @var DocversionThinner
     */
    private $thinner;

    /**
     * @param DocversionStore|null   $store
     * @param DocversionThinner|null $thinner
     */
    public function __construct(?DocversionStore $store = null, ?DocversionThinner $thinner = null)
    {
        $this->store = $store ?? new DocversionStore();
        $this->thinner = $thinner ?? new DocversionThinner();
    }

    /**
     * Runs one reconcile pass.
     *
     * @param  \DateTimeImmutable $slot
     * @param  \DateTimeImmutable $deadline when the work must have stopped
     * @return array counts, e.g. ['thinned' => 12]
     */
    public function run(\DateTimeImmutable $slot, \DateTimeImmutable $deadline): array
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $thinned = 0;
        $orphans = 0;

        $after = '';
        while (!$this->expired($deadline)) {
            $docIds = $this->store->docIdsToThin($now, self::BATCH, $after);
            if (!$docIds) {
                break;
            }
            foreach ($docIds as $docId) {
                if ($this->expired($deadline)) {
                    break 2;
                }
                $after = $docId;
                try {
                    $thinned += $this->store->deleteVersions($this->thinner->select($this->store->versionsOf($docId), $now));
                } catch (\Throwable $e) {
                    // One bad doc must not block the rest; it is tried again next tick.
                    error_log('docs.reconcile: thinning ' . $docId . ' failed: ' . $e->getMessage());
                }
            }
        }

        $cutoff = $now->modify('-' . self::ORPHAN_AGE_SECONDS . ' seconds');
        while (!$this->expired($deadline)) {
            $removed = $this->store->deleteOrphanStates($cutoff, self::BATCH);
            $orphans += $removed;
            if ($removed < self::BATCH) {
                break;
            }
        }

        return ['thinned' => $thinned, 'orphanStates' => $orphans];
    }

    /**
     * @param  \DateTimeImmutable $deadline
     * @return bool
     */
    private function expired(\DateTimeImmutable $deadline): bool
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC')) >= $deadline;
    }
}
