<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Core\MVC\Models\Query;

use Gaia\Exception\BadRequest;

/**
 * The field-name list parameters of a list request: `sort` (with `order`), `group` and the columns of `fields`.
 *
 * Each accepts plain field names only, `field` or `alias.field`; any other form (a function, a sub-expression, a
 * bare `*`) is a BadRequest. Field ACL and the system-field rule check names, so an expression would carry a denied
 * or hidden column past them into the query, where sorting or grouping on it reveals its values (agaia-4669).
 *
 * - sort: comma-separated `[-|+]field [ASC|DESC]` parts;
 * - group: comma-separated `field` parts;
 * - order: `ASC` or `DESC` in any case, or empty;
 * - a `fields` column: `field` or `alias.field`, optionally followed by `AS <alias>`, or `alias.*`.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Core\Mvc\Models\Query
 * @category FieldListParam
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class FieldListParam
{
    /**
     * A field name: `field` or `alias.field`.
     */
    const FIELD = '(?:[A-Za-z_][A-Za-z0-9_]*\.)?[A-Za-z_][A-Za-z0-9_]*';

    /**
     * The field names a `sort` parameter orders by.
     *
     * @param  mixed $raw The `sort` parameter: a comma-separated string or a list of parts.
     * @return array
     * @throws BadRequest When a part is not a field name, optionally signed and followed by ASC or DESC
     */
    public static function sortFields($raw)
    {
        return self::fields(
            $raw,
            '/^[-+]?(' . self::FIELD . ')(?:\s+(?:ASC|DESC))?$/i',
            'Invalid sort: "%s" is not a field name, optionally followed by ASC or DESC.'
        );
    }

    /**
     * The field names a `group` parameter groups by.
     *
     * @param  mixed $raw The `group` parameter: a comma-separated string or a list of parts.
     * @return array
     * @throws BadRequest When a part is not a field name
     */
    public static function groupFields($raw)
    {
        return self::fields($raw, '/^(' . self::FIELD . ')$/', 'Invalid group: "%s" is not a field name.');
    }

    /**
     * Throw a BadRequest unless the `order` parameter is empty, ASC or DESC.
     *
     * @param  mixed $order
     * @return void
     * @throws BadRequest
     */
    public static function assertOrder($order)
    {
        if (empty($order)) {
            return;
        }

        if (!is_string($order) || !preg_match('/^\s*(ASC|DESC)\s*$/i', $order)) {
            $shown = is_string($order) ? $order : gettype($order);
            throw new BadRequest('Invalid order: "' . $shown . '" is not ASC or DESC.');
        }
    }

    /**
     * Split a `fields` column into the alias it is qualified with and the field it names.
     *
     * @param  string $column
     * @return array {alias: string|null, field: string} The field is `*` for `alias.*`; alias is null for a bare name.
     * @throws BadRequest When the column is not a field name, optionally followed by AS and an alias
     */
    public static function selectColumn($column)
    {
        $pattern = '/^(?:([A-Za-z_][A-Za-z0-9_]*)\.)?([A-Za-z_][A-Za-z0-9_]*|\*)(\s+AS\s+[A-Za-z_][A-Za-z0-9_]*)?$/i';
        $expression = is_string($column) ? trim($column) : '';

        // `*` needs an alias to qualify it and takes no column alias of its own.
        if (!preg_match($pattern, $expression, $matches)
            || ($matches[2] === '*' && ($matches[1] === '' || !empty($matches[3])))
        ) {
            $shown = is_string($column) ? $column : gettype($column);
            throw new BadRequest(
                'Invalid fields: "' . $shown . '" is not a field name, optionally followed by AS and an alias.'
            );
        }

        return [
            'alias' => $matches[1] !== '' ? $matches[1] : null,
            'field' => $matches[2],
        ];
    }

    /**
     * The field names of a comma-separated list whose every part matches the pattern.
     *
     * @param  mixed  $raw
     * @param  string $pattern Captures the field name as group 1.
     * @param  string $message sprintf format for the BadRequest, given the offending part.
     * @return array
     * @throws BadRequest
     */
    private static function fields($raw, $pattern, $message)
    {
        // The same emptiness rule as Clause::prepareOrderBy / prepareGroupBy, so both read a list alike.
        if (empty($raw)) {
            return [];
        }

        if (is_array($raw)) {
            $raw = implode(',', array_map(function ($part) use ($message) {
                if (!is_scalar($part)) {
                    throw new BadRequest(sprintf($message, gettype($part)));
                }

                return (string) $part;
            }, $raw));
        }

        if (!is_scalar($raw)) {
            throw new BadRequest(sprintf($message, gettype($raw)));
        }

        $fields = [];
        foreach (explode(',', (string) $raw) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            if (!preg_match($pattern, $part, $matches)) {
                throw new BadRequest(sprintf($message, $part));
            }

            $fields[] = $matches[1];
        }

        return $fields;
    }
}
