<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Execution;

use Gaia\Libraries\Integrations\RateLimit;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;
use Phalcon\Di\Di;

/**
 * The token buckets that pace calls to a remote system (Integrations D-011), one row of integration_rate_buckets per
 * key. A call takes one token with a single upsert that creates a missing bucket full, or refills one (by the time
 * since refilledAt, up to the burst) and decrements it, so concurrent workers never take the same token.
 *
 * The take runs on a connection of its own, outside any transaction, so it commits at once: the bucket row is locked
 * only for that statement, not for the call that follows, and a token stays spent when the attempt that took it fails
 * and rolls back (the request may already have reached the remote).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Execution
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RateBuckets
{
    /**
     * Buckets count thousandths of a token, so a refill is exact in an integer column.
     */
    private const MILLI = 1000;

    private const NOW = '(now() AT TIME ZONE \'UTC\')';

    /**
     * The bucket's tokens after the refill since refilledAt, capped at the burst. Computed in double precision and cast
     * only once capped, so a bucket idle for months does not overflow the integer column. Parameters: burst in
     * millitokens, millitokens added per second.
     */
    private const REFILLED = 'CAST(LEAST(CAST(? AS float), b.millitokens + FLOOR(GREATEST(0, EXTRACT(EPOCH FROM ('
        . self::NOW . ' - b."refilledAt"))) * CAST(? AS float))) AS int)';

    /**
     * @var callable fn(): AdapterInterface
     */
    private $connect;

    private ?AdapterInterface $db = null;

    /**
     * @param callable $connect fn(): AdapterInterface, a connection that is not in a transaction; opened at the first take
     */
    public function __construct(callable $connect)
    {
        $this->connect = $connect;
    }

    /**
     * Buckets on a new connection of their own, opened only when a paced call first takes a token.
     *
     * @return self
     */
    public static function onOwnConnection(): self
    {
        return new self(function (): AdapterInterface {
            // `get`, not `getShared`: a new connection, so the take commits outside the job's transaction.
            return Di::getDefault()->get('db');
        });
    }

    /**
     * Take one token.
     *
     * @param string $key
     * @param RateLimit $limit
     * @return int|null Null when a token was taken; else the seconds (at least 1) until the next one
     * @throws \LogicException When the connection is in a transaction (the take would not commit at once)
     */
    public function take(string $key, RateLimit $limit): ?int
    {
        $db = $this->db();
        $burst = $limit->burst() * self::MILLI;
        $rate = $limit->refillPerSecond() * self::MILLI;
        $taken = $db->fetchOne(
            'INSERT INTO integration_rate_buckets AS b (id, "key", millitokens, "refilledAt") VALUES (?, ?, CAST(? AS int), '
            . self::NOW . ') ON CONFLICT ("key") DO UPDATE SET millitokens = ' . self::REFILLED . ' - ' . self::MILLI
            . ', "refilledAt" = ' . self::NOW . ' WHERE ' . self::REFILLED . ' >= ' . self::MILLI . ' RETURNING b.millitokens',
            Enum::FETCH_ASSOC,
            [\Gaia\Libraries\Utils\create_guid(), $key, $burst - self::MILLI, $burst, $rate, $burst, $rate]
        );
        if ($taken) {
            return null;
        }
        $row = $db->fetchOne(
            'SELECT ' . self::REFILLED . ' AS millitokens FROM integration_rate_buckets b WHERE b."key" = ?',
            Enum::FETCH_ASSOC,
            [$burst, $rate, $key]
        );
        $missing = self::MILLI - (int) ($row['millitokens'] ?? 0);

        return max(1, (int) ceil($missing / $rate));
    }

    /**
     * @return AdapterInterface
     */
    private function db(): AdapterInterface
    {
        if ($this->db === null) {
            $this->db = ($this->connect)();
        }
        if ($this->db->isUnderTransaction()) {
            throw new \LogicException('Rate buckets need a connection outside any transaction, so a take commits at once.');
        }

        return $this->db;
    }
}
