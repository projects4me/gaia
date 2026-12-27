<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * The runtime_health table (Runtime D-020): one row per runtime, written by an upsert and read for the judge.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RuntimeHealthReports implements RuntimeHealthSource
{
    /**
     * Insert the calling client's row, or replace it in place, in one statement and without reading first. The
     * runtime is the Serviceclient record of the oauth client id; an unknown or deleted client writes nothing.
     * `reportedAt` is the database clock in UTC.
     */
    private const UPSERT = 'INSERT INTO runtime_health (id, "runtimeId", "serviceClientId", "dockerHealthy", load1, "cpuCount",'
        . ' "memAvailablePercent", "runningSuites", "gaiaReachable", "reportedAt", deleted)'
        . ' SELECT ?, sc.id, ?, CAST(? AS boolean), CAST(? AS double precision), CAST(? AS integer),'
        . ' CAST(? AS double precision), ?, CAST(? AS boolean), (now() AT TIME ZONE \'UTC\'), false'
        . ' FROM serviceclients sc WHERE sc."clientId" = ? AND sc.deleted = false'
        . ' ON CONFLICT ("runtimeId") DO UPDATE SET "serviceClientId" = EXCLUDED."serviceClientId",'
        . ' "dockerHealthy" = EXCLUDED."dockerHealthy", load1 = EXCLUDED.load1, "cpuCount" = EXCLUDED."cpuCount",'
        . ' "memAvailablePercent" = EXCLUDED."memAvailablePercent", "runningSuites" = EXCLUDED."runningSuites",'
        . ' "gaiaReachable" = EXCLUDED."gaiaReachable", "reportedAt" = EXCLUDED."reportedAt", deleted = false'
        . ' RETURNING id';

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @param AdapterInterface $db the shared `db` service
     */
    public function __construct(AdapterInterface $db)
    {
        $this->db = $db;
    }

    /**
     * Record the report of the runtime behind the oauth client.
     *
     * @param  string $newId           the id the row gets when it is the runtime's first report
     * @param  string $clientId        the calling service client's oauth client id
     * @param  bool   $dockerHealthy
     * @param  float  $load1
     * @param  int    $cpuCount
     * @param  float  $memAvailablePercent
     * @param  string $runningSuites   JSON list of repository names
     * @param  bool   $gaiaReachable
     * @return string the id of the runtime's row
     */
    public function record(string $newId, string $clientId, bool $dockerHealthy, float $load1, int $cpuCount, float $memAvailablePercent, string $runningSuites, bool $gaiaReachable): string
    {
        $row = $this->db->fetchOne(
            self::UPSERT,
            Enum::FETCH_ASSOC,
            [$newId, $clientId, $dockerHealthy ? 'true' : 'false', $load1, $cpuCount, $memAvailablePercent, $runningSuites, $gaiaReachable ? 'true' : 'false', $clientId]
        );

        if (!is_array($row) || !isset($row['id'])) {
            throw new \RuntimeException('The runtime health report was not recorded: the caller is not a live service client.');
        }

        return (string) $row['id'];
    }

    /**
     * @param  string $runtimeId the Serviceclient record id
     * @return array|null the row with `ageSeconds` (database clock), null when the runtime never reported
     */
    public function latest(string $runtimeId): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT "dockerHealthy", load1, "cpuCount", "memAvailablePercent", "runningSuites", "gaiaReachable",'
            . ' EXTRACT(EPOCH FROM ((now() AT TIME ZONE \'UTC\') - "reportedAt")) AS "ageSeconds"'
            . ' FROM runtime_health WHERE "runtimeId" = ? AND deleted = false',
            Enum::FETCH_ASSOC,
            [$runtimeId]
        );
        if (!is_array($row)) {
            return null;
        }
        $suites = json_decode((string) $row['runningSuites'], true);

        return [
            'dockerHealthy' => filter_var($row['dockerHealthy'], FILTER_VALIDATE_BOOLEAN),
            'load1' => (float) $row['load1'],
            'cpuCount' => (int) $row['cpuCount'],
            'memAvailablePercent' => (float) $row['memAvailablePercent'],
            'runningSuites' => is_array($suites) ? array_values($suites) : [],
            'gaiaReachable' => filter_var($row['gaiaReachable'], FILTER_VALIDATE_BOOLEAN),
            'ageSeconds' => (float) $row['ageSeconds'],
        ];
    }
}
