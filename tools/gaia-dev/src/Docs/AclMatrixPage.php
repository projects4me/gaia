<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace GaiaDev\Docs;

use GaiaDev\Query\GraphReader;

/**
 * The ACL matrix: one row per resource, one column per auth profile, one letter
 * per action the profile may perform.
 *
 * @author Hammad Hassan <gollomer@gmail.com>
 * @package GaiaDev\Docs
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AclMatrixPage implements PageBuilder
{
    /**
     * action => letter in a cell
     */
    private const ACTIONS = ['get' => 'g', 'create' => 'c', 'update' => 'u', 'delete' => 'd'];

    /**
     * {@inheritdoc}
     */
    public function build(GraphReader $graph): array
    {
        $profiles = array_keys($graph->nodes('profile'));
        $allowed = [];
        foreach ($graph->nodes('profile') as $profile) {
            foreach (['grants' => false, 'grants_members' => true] as $edge => $members) {
                foreach ($graph->out($profile, $edge) as $permission) {
                    $allowed[$profile['key']][$permission['key']] = $members;
                }
            }
        }

        $rows = [];
        foreach ($graph->nodes('controller') as $resource => $controller) {
            $row = [$resource];
            $map = $this->permissionMap($graph, $controller);
            foreach ($profiles as $profile) {
                $row[] = $this->cell($allowed, $profile, $resource, $map);
            }
            $rows[] = $row;
        }

        $lines = Markdown::page('ACL matrix', 'the seeded roles in tools/api-tester/harness/prepare-test-db.sh');
        $lines = array_merge($lines, Markdown::section('How to read', [
            '- One row per resource, one column per api-tester auth profile.',
            '- A cell lists the actions the profile may perform: `g` get, `c` create, `u` update, `d` delete.',
            '- An upper case letter allows the action on project members only; `-` means not granted.',
            '- An action in a resource permission map (`acl.permissions`, RBAC D-075) shows the grant of the mapped permission;'
                . ' when it lists several, the best grant among them.',
            '- `gaia-dev acl <resource> [profile]` explains one resource, including field permissions.',
        ]));
        $lines = array_merge(
            $lines,
            Markdown::section('Matrix', Markdown::table(array_merge(['Resource'], $profiles), $rows))
        );

        return ['acl-matrix.md' => Markdown::render($lines)];
    }

    /**
     * @param array $allowed profile => permission key => whether limited to members
     * @param string $profile
     * @param string $resource
     * @param array $map action => the permission, or list of permissions, that authorizes it (RBAC D-075)
     * @return string e.g. "gC--"
     */
    private function cell(array $allowed, string $profile, string $resource, array $map): string
    {
        $cell = '';
        foreach (self::ACTIONS as $action => $letter) {
            $keys = isset($map[$action]) ? array_map('strtolower', (array) $map[$action]) : [$resource . '.' . $action];
            $membersOnly = $this->membersOnly($allowed[$profile] ?? [], $keys);
            if ($membersOnly === null) {
                $cell .= '-';
            } else {
                $cell .= $membersOnly ? strtoupper($letter) : $letter;
            }
        }

        return $cell;
    }

    /**
     * How the profile holds the best of the permissions, any one of which authorizes the action.
     *
     * @param array $granted permission key => whether limited to members
     * @param string[] $keys
     * @return bool|null null when none is granted, false when one is granted on all records, else true
     */
    private function membersOnly(array $granted, array $keys): ?bool
    {
        $membersOnly = null;
        foreach ($keys as $key) {
            if (isset($granted[$key])) {
                $membersOnly = ($membersOnly ?? true) && $granted[$key];
            }
        }

        return $membersOnly;
    }

    /**
     * The permission map of the model a controller serves.
     *
     * @param GraphReader $graph
     * @param array $controller
     * @return array action => permission, or list of permissions any one of which authorizes it
     */
    private function permissionMap(GraphReader $graph, array $controller): array
    {
        $models = $graph->out($controller, 'serves');
        $map = $models ? ($models[0]['attributes']['acl']['permissions'] ?? null) : null;

        return is_array($map) ? $map : [];
    }
}
