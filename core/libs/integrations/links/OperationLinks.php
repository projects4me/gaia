<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Links;

use Gaia\Libraries\Integrations\OperationDescriptor;
use Gaia\Libraries\Integrations\OperationLink;

/**
 * Applies an operation's link role to a call (Integrations D-014), on LinkStore: finds the subject's link a creates or
 * targets call reads, supplies a targets call's remoteId from it, and records the link a successful create returns.
 * The execute job and the dry run use it, so both resolve a call the same way.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Links
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class OperationLinks
{
    /**
     * The most a remote id or key may be, in characters: their integration_links columns.
     */
    public const MAX_REMOTE_ID = 255;

    private LinkStore $store;

    /**
     * @param LinkStore $store On the caller's connection, so a recorded link joins its transaction
     */
    public function __construct(LinkStore $store)
    {
        $this->store = $store;
    }

    /**
     * The subject's link of the operation's remote type, through the connection.
     *
     * @param string $connectionId
     * @param OperationDescriptor $operation
     * @param LinkSubject|null $subject
     * @return array|null The link's columns; null when the operation has no link role, there is no subject or no link
     */
    public function find(string $connectionId, OperationDescriptor $operation, ?LinkSubject $subject): ?array
    {
        $link = $operation->link();
        if ($link === null || $subject === null) {
            return null;
        }

        return $this->store->find($connectionId, $subject->entityType(), $subject->localId(), $link->remoteType());
    }

    /**
     * Whether a targets call needs the link to name its remote record: its input has no remoteId of its own (an
     * integer or a non-blank string).
     *
     * @param OperationDescriptor $operation
     * @param array $input
     * @return bool
     */
    public static function needsTarget(OperationDescriptor $operation, array $input): bool
    {
        $link = $operation->link();
        $remoteId = $input[OperationLink::REMOTE_ID] ?? null;
        $given = is_int($remoteId) || (is_string($remoteId) && trim($remoteId) !== '');

        return $link !== null && $link->isTargets() && !$given;
    }

    /**
     * Why a targets call that needs a link cannot be made: it has none and the operation does not declare not_linked.
     *
     * @param string $operationName
     * @param OperationLink $link
     * @param LinkSubject|null $subject
     * @return string
     */
    public static function missingTarget(string $operationName, OperationLink $link, ?LinkSubject $subject): string
    {
        $record = $subject === null
            ? 'the step names no Gaia record'
            : "{$subject->entityType()} {$subject->localId()} is not linked to a {$link->remoteType()} through the connection";

        return "Operation {$operationName} needs a " . OperationLink::REMOTE_ID . ": the input has none and {$record}.";
    }

    /**
     * The input with the link's remote id.
     *
     * @param array $input
     * @param array $link As find() returns it
     * @return array
     */
    public static function withTarget(array $input, array $link): array
    {
        $input[OperationLink::REMOTE_ID] = (string) $link['remoteId'];

        return $input;
    }

    /**
     * The output of a call the link answers (already_linked): the remote record's id, key and URL.
     *
     * @param array $link As find() returns it
     * @return array
     */
    public static function output(array $link): array
    {
        return [
            OperationLink::REMOTE_ID => (string) $link['remoteId'],
            OperationLink::REMOTE_KEY => $link['remoteKey'] ?? null,
            OperationLink::REMOTE_URL => $link['remoteUrl'] ?? null,
        ];
    }

    /**
     * The remote id a create's output carries.
     *
     * @param array $output
     * @return string|null Null when the output has no non-blank remoteId that fits its column
     */
    public static function createdId(array $output): ?string
    {
        $id = self::text($output[OperationLink::REMOTE_ID] ?? null, self::MAX_REMOTE_ID);

        return $id !== null && trim($id) !== '' ? $id : null;
    }

    /**
     * Link the subject to the remote record a successful create returned.
     *
     * @param string $connectionId
     * @param string $workspaceId The connection's workspace
     * @param OperationDescriptor $operation A creates operation
     * @param LinkSubject $subject
     * @param array $output The create's output; its remoteId is checked by the caller (createdId)
     * @return string The link's id
     * @throws LinkConflict When the remote record is linked to another Gaia record of the connection
     */
    public function record(
        string $connectionId,
        string $workspaceId,
        OperationDescriptor $operation,
        LinkSubject $subject,
        array $output
    ): string {
        return $this->store->link(
            $connectionId,
            $workspaceId,
            $subject->entityType(),
            $subject->localId(),
            $operation->link()->remoteType(),
            (string) self::createdId($output),
            self::text($output[OperationLink::REMOTE_KEY] ?? null, self::MAX_REMOTE_ID),
            self::text($output[OperationLink::REMOTE_URL] ?? null, null)
        );
    }

    /**
     * @param mixed $value
     * @param int|null $max The most characters kept; a longer value is dropped, null for no limit
     * @return string|null A non-empty string or integer as text, else null
     */
    private static function text($value, ?int $max): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value) || $value === '' || ($max !== null && mb_strlen($value) > $max)) {
            return null;
        }

        return $value;
    }
}
