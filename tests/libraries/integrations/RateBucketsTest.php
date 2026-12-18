<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\Execution\RateBuckets;
use Gaia\Libraries\Integrations\RateLimit;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;
use PHPUnit\Framework\TestCase;

/**
 * The token buckets that pace calls to a remote (Integrations D-011), against the database.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RateBucketsTest extends TestCase
{
    private AdapterInterface $db;
    private AdapterInterface $other;
    private RateBuckets $buckets;
    private array $keys = [];

    protected function setUp(): void
    {
        $di = \Phalcon\Di\Di::getDefault();
        $this->db = $di->get('db');
        $this->other = $di->get('db');
        $this->buckets = new RateBuckets(function () {
            return $this->db;
        });
    }

    protected function tearDown(): void
    {
        foreach ([$this->db, $this->other] as $db) {
            if ($db->isUnderTransaction()) {
                $db->rollback();
            }
        }
        foreach ($this->keys as $key) {
            $this->other->execute('DELETE FROM integration_rate_buckets WHERE "key" = ?', [$key]);
        }
    }

    public function testANewBucketStartsFullAndRefusesOnceEmptyWithTheWaitForTheNextToken()
    {
        $key = $this->key();
        $limit = new RateLimit(2, 60);

        $this->assertNull($this->buckets->take($key, $limit));
        $this->assertNull($this->buckets->take($key, $limit));
        $wait = $this->buckets->take($key, $limit);

        // One token every 30 s.
        $this->assertGreaterThanOrEqual(29, $wait);
        $this->assertLessThanOrEqual(30, $wait);
        $this->assertSame(0, $this->millitokens($key));
    }

    public function testTheWaitIsRoundedUpToWholeSeconds()
    {
        $key = $this->key();
        $limit = new RateLimit(3600, 3600, 1);

        $this->assertNull($this->buckets->take($key, $limit));

        // One token a second, a fraction of which has passed.
        $this->assertSame(1, $this->buckets->take($key, $limit));
    }

    public function testTheBucketRefillsWithTheTimeSinceItsLastTake()
    {
        $key = $this->key();
        $limit = new RateLimit(2, 60);
        $this->buckets->take($key, $limit);
        $this->buckets->take($key, $limit);
        $this->assertNotNull($this->buckets->take($key, $limit));

        $this->backdate($key, '31 seconds');

        $this->assertNull($this->buckets->take($key, $limit));
        $this->assertNotNull($this->buckets->take($key, $limit), 'one token came back, not two');
    }

    public function testALongIdleBucketRefillsOnlyToItsBurst()
    {
        $key = $this->key();
        $limit = new RateLimit(5000, 3600, 3);
        $this->buckets->take($key, $limit);

        // Idle for years: the refill is capped before it reaches the integer column.
        $this->backdate($key, '3 years');

        $this->assertNull($this->buckets->take($key, $limit));
        $this->assertSame(2000, $this->millitokens($key));
    }

    public function testBucketsOfDifferentKeysAreApart()
    {
        $first = $this->key();
        $second = $this->key();
        $limit = new RateLimit(1, 60);

        $this->assertNull($this->buckets->take($first, $limit));
        $this->assertNotNull($this->buckets->take($first, $limit));
        $this->assertNull($this->buckets->take($second, $limit));
    }

    public function testATakeIsCommittedAtOnceAndRefusesAConnectionInATransaction()
    {
        $key = $this->key();
        $this->buckets->take($key, new RateLimit(2, 60));

        // Another connection sees the spent token while it is taken, and can take the last one without waiting.
        $this->other->begin();
        $this->assertSame(1000, (int) $this->other->fetchOne('SELECT millitokens FROM integration_rate_buckets WHERE "key" = ? FOR UPDATE NOWAIT', Enum::FETCH_ASSOC, [$key])['millitokens']);
        $this->other->rollback();

        $this->db->begin();
        try {
            $this->buckets->take($key, new RateLimit(2, 60));
            $this->fail('took a token inside a transaction');
        } catch (\LogicException $refused) {
            $this->assertStringContainsString('outside any transaction', $refused->getMessage());
        }
    }

    private function key(): string
    {
        $key = 'test:' . bin2hex(random_bytes(8));
        $this->keys[] = $key;

        return $key;
    }

    private function backdate(string $key, string $interval): void
    {
        $this->other->execute(
            'UPDATE integration_rate_buckets SET "refilledAt" = "refilledAt" - CAST(? AS interval) WHERE "key" = ?',
            [$interval, $key]
        );
    }

    private function millitokens(string $key): int
    {
        return (int) $this->other->fetchOne('SELECT millitokens FROM integration_rate_buckets WHERE "key" = ?', Enum::FETCH_ASSOC, [$key])['millitokens'];
    }
}
