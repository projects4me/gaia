<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Links;

use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

use function Gaia\Libraries\Utils\create_guid;

/**
 * The table gateway of integration_links (Integrations D-013): looks a link up from the Gaia side or the remote side
 * and writes one as an upsert, on the caller's connection, so it joins the caller's transaction (the execute job's).
 * It takes plain values; connectors never use it (D-001), the code that runs them does.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Links
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LinkStore
{
    private const UNIQUE_VIOLATION = '23505';
    private const SAVEPOINT = 'integration_link';

    /**
     * The columns a link is read with.
     */
    private const COLUMNS = 'id, "connectionId", "workspaceId", "entityType", "localId", "remoteType", "remoteId",'
        . ' "remoteKey", "remoteUrl", "remoteVersion", "lastSyncedHash", "lastSyncedAt", "dateCreated", "dateModified"';

    /**
     * One statement: insert the link, or point the Gaia record's existing link of this remote type at the given
     * remote record. Re-pointing at another remote record clears the sync state kept for the old one (SET reads the
     * row's old values).
     */
    private const UPSERT = 'INSERT INTO integration_links (id, "connectionId", "workspaceId", "entityType", "localId",'
        . ' "remoteType", "remoteId", "remoteKey", "remoteUrl", "dateCreated", "dateModified")'
        . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, (now() AT TIME ZONE \'UTC\'), (now() AT TIME ZONE \'UTC\'))'
        . ' ON CONFLICT ("connectionId", "entityType", "localId", "remoteType") DO UPDATE SET'
        . ' "workspaceId" = EXCLUDED."workspaceId", "remoteId" = EXCLUDED."remoteId",'
        . ' "remoteKey" = EXCLUDED."remoteKey", "remoteUrl" = EXCLUDED."remoteUrl",'
        . ' "remoteVersion" = CASE WHEN integration_links."remoteId" = EXCLUDED."remoteId"'
        . ' THEN integration_links."remoteVersion" END,'
        . ' "lastSyncedHash" = CASE WHEN integration_links."remoteId" = EXCLUDED."remoteId"'
        . ' THEN integration_links."lastSyncedHash" END,'
        . ' "lastSyncedAt" = CASE WHEN integration_links."remoteId" = EXCLUDED."remoteId"'
        . ' THEN integration_links."lastSyncedAt" END,'
        . ' "dateModified" = EXCLUDED."dateModified"'
        . ' RETURNING id';

    private AdapterInterface $db;

    /**
     * @param AdapterInterface $db
     */
    public function __construct(AdapterInterface $db)
    {
        $this->db = $db;
    }

    /**
     * The link of a Gaia record to its remote record of a type, through a connection.
     *
     * @param string $connectionId
     * @param string $entityType The Gaia model name, e.g. Issue
     * @param string $localId
     * @param string $remoteType e.g. jira.issue
     * @return array|null The link's columns, or null when there is none
     */
    public function find(string $connectionId, string $entityType, string $localId, string $remoteType): ?array
    {
        return $this->fetch(
            '"connectionId" = ? AND "entityType" = ? AND "localId" = ? AND "remoteType" = ?',
            [$connectionId, $entityType, $localId, $remoteType]
        );
    }

    /**
     * The link of a remote record to its Gaia record, through a connection.
     *
     * @param string $connectionId
     * @param string $remoteType
     * @param string $remoteId
     * @return array|null The link's columns, or null when there is none
     */
    public function findByRemote(string $connectionId, string $remoteType, string $remoteId): ?array
    {
        return $this->fetch(
            '"connectionId" = ? AND "remoteType" = ? AND "remoteId" = ?',
            [$connectionId, $remoteType, $remoteId]
        );
    }

    /**
     * Link a Gaia record to a remote record: one upsert on the Gaia side's key, so concurrent calls make one row.
     * A Gaia record already linked to a remote record of this type is re-pointed at the given one; the remote key
     * and URL are replaced with the given values (null included), and its sync state is cleared.
     *
     * @param string      $connectionId
     * @param string      $workspaceId The connection's workspace
     * @param string      $entityType  The Gaia model name, e.g. Issue
     * @param string      $localId
     * @param string      $remoteType  e.g. jira.issue
     * @param string      $remoteId
     * @param string|null $remoteKey   The human key, e.g. PROJ-12
     * @param string|null $remoteUrl
     * @return string The link's id
     * @throws LinkConflict When the remote record is linked to another Gaia record of the connection
     */
    public function link(
        string $connectionId,
        string $workspaceId,
        string $entityType,
        string $localId,
        string $remoteType,
        string $remoteId,
        ?string $remoteKey = null,
        ?string $remoteUrl = null
    ): string {
        $values = [
            create_guid(), $connectionId, $workspaceId, $entityType, $localId, $remoteType, $remoteId, $remoteKey,
            $remoteUrl,
        ];

        try {
            return $this->upsert($values);
        } catch (\PDOException $first) {
            if ($first->getCode() !== self::UNIQUE_VIOLATION) {
                throw $first;
            }
        }

        // The remote side's index can refuse a row a concurrent call inserted at the same time before the upsert's
        // own key sees it; once that call has committed, the retry updates its row instead. A fresh id keeps a
        // conflict on the retry down to the remote side's index.
        $values[0] = create_guid();
        try {
            return $this->upsert($values);
        } catch (\PDOException $second) {
            if ($second->getCode() !== self::UNIQUE_VIOLATION) {
                throw $second;
            }
            throw new LinkConflict($connectionId, $remoteType, $remoteId, $second);
        }
    }

    /**
     * Run the upsert; inside a transaction, in a savepoint so a refused row does not abort the caller's transaction.
     *
     * @param array $values
     * @return string The link's id
     */
    private function upsert(array $values): string
    {
        if (!$this->db->isUnderTransaction()) {
            return $this->db->fetchOne(self::UPSERT, Enum::FETCH_ASSOC, $values)['id'];
        }

        $this->db->execute('SAVEPOINT ' . self::SAVEPOINT);
        try {
            $row = $this->db->fetchOne(self::UPSERT, Enum::FETCH_ASSOC, $values);
        } catch (\Throwable $error) {
            try {
                $this->db->execute('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
                $this->db->execute('RELEASE SAVEPOINT ' . self::SAVEPOINT);
            } catch (\Throwable $cleanup) {
                // Keep the upsert's error: link() decides on its SQLSTATE; the caller's transaction is lost anyway.
            }
            throw $error;
        }
        $this->db->execute('RELEASE SAVEPOINT ' . self::SAVEPOINT);

        return $row['id'];
    }

    /**
     * @param string $where
     * @param array  $values
     * @return array|null
     */
    private function fetch(string $where, array $values): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM integration_links WHERE ' . $where,
            Enum::FETCH_ASSOC,
            $values
        );

        return is_array($row) ? $row : null;
    }
}
