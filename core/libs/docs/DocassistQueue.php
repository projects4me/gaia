<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Docs;

/**
 * Moves a Docassist row out of queued once Gaia has handed it to Ares (Docs AI, D-008).
 *
 * The move is a single conditional update: only a row that is still queued changes. Ares may start the request and
 * update the row (running, done, ...) before its 202 reaches Gaia; that newer status is kept, never moved back. The
 * update goes around docassistBehavior on purpose: the behavior lets only the acting agent update a row, and this is
 * Gaia's own step in the request's life, not a client's write.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Library
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocassistQueue
{
    const FORMAT = 'Y-m-d H:i:s';

    /**
     * Move the row from queued to $status. A failed row is finished: its dateFinished is set.
     *
     * @param  string      $id
     * @param  string      $status sent or failed
     * @param  string|null $reason the reason code of a failed row
     * @return string|null The row's status afterwards: $status when it was still queued, else the status Ares set;
     *                     null when the row does not exist
     */
    public function leave(string $id, string $status, ?string $reason = null): ?string
    {
        $db = $this->db();
        $finished = $status === 'failed' ? gmdate(self::FORMAT) : null;
        $db->execute(
            'UPDATE docassists SET status = ?, reason = ?, "dateFinished" = ? WHERE id = ? AND status = \'queued\'',
            [$status, $reason, $finished, $id]
        );
        if ($db->affectedRows() > 0) {
            return $status;
        }
        $row = $db->fetchOne(
            'SELECT status FROM docassists WHERE id = ?',
            \Phalcon\Db\Enum::FETCH_ASSOC,
            [$id]
        );
        return is_array($row) ? (string) $row['status'] : null;
    }

    /**
     * @return \Phalcon\Db\Adapter\AdapterInterface
     */
    protected function db()
    {
        return \Phalcon\Di\Di::getDefault()->getShared('db');
    }
}
