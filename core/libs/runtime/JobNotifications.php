<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

use Phalcon\Db\Adapter\AdapterInterface;

/**
 * The Postgres notifications that wake a worker (PP-005; Runtime D-004): LISTEN on channels of one connection and wait
 * for what NOTIFY sends on them.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JobNotifications
{
    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @param AdapterInterface $db The connection to listen on; it must not hold long transactions
     */
    public function __construct(AdapterInterface $db)
    {
        $this->db = $db;
    }

    /**
     * Listen on channels.
     *
     * @param string[] $channels Lower-case identifiers, e.g. p4m_jobs
     * @return void
     * @throws \InvalidArgumentException When a channel is not a plain identifier
     */
    public function listen(array $channels): void
    {
        foreach ($channels as $channel) {
            // LISTEN takes an identifier, which cannot be a bound parameter: only plain names are allowed.
            if (!preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $channel)) {
                throw new \InvalidArgumentException("'{$channel}' is not a channel name.");
            }
            $this->db->execute('LISTEN ' . $channel);
        }
    }

    /**
     * Wait up to $timeoutMs for a notification, then take every other one already delivered.
     *
     * @param int $timeoutMs 0 to only take what was already delivered
     * @return array[] Each ['channel' => string, 'payload' => string], in the order they came
     */
    public function wait(int $timeoutMs): array
    {
        $pdo = $this->db->getInternalHandler();
        $notifications = [];
        $timeout = max(0, $timeoutMs);
        while (($notification = $this->next($pdo, $timeout)) !== null) {
            $notifications[] = $notification;
            $timeout = 0;
        }

        return $notifications;
    }

    /**
     * @param \PDO $pdo
     * @param int $timeoutMs
     * @return array|null
     */
    private function next(\PDO $pdo, int $timeoutMs): ?array
    {
        if ($pdo instanceof \Pdo\Pgsql) {
            $notification = $pdo->getNotify(\PDO::FETCH_ASSOC, $timeoutMs);
        } else {
            // Phalcon connects with `new PDO`, not PDO::connect, so its handle is a plain PDO whose pgsqlGetNotify is
            // deprecated since PHP 8.5 (and gone in PHP 9, see docs/upgrade/php9.md). Only that notice is muted.
            set_error_handler(function (): bool {
                return true;
            }, E_DEPRECATED);
            try {
                $notification = $pdo->pgsqlGetNotify(\PDO::FETCH_ASSOC, $timeoutMs);
            } finally {
                restore_error_handler();
            }
        }
        if (!is_array($notification)) {
            return null;
        }

        return [
            'channel' => (string) ($notification['message'] ?? ''),
            'payload' => (string) ($notification['payload'] ?? ''),
        ];
    }
}
