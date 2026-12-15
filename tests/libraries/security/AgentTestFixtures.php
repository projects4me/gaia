<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Security;

/**
 * Database fixtures shared by the agent tests: a human user to act as, and
 * removal of every agent the tests create (emails `unit-agent-%@gaia.test`).
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentTestFixtures
{
    /**
     * The workspace every test agent belongs to.
     */
    public const WORKSPACE_ID = 'unit-agent-workspace-1';

    /**
     * Create or revive an Active human user.
     *
     * @param  string $id
     * @param  string $email
     * @return void
     */
    public static function ensureHumanUser($id, $email)
    {
        $db = \Phalcon\Di\Di::getDefault()->get('db');
        $db->execute('DELETE FROM workspaces WHERE id = ?', [self::WORKSPACE_ID]);
        $db->execute(
            "INSERT INTO workspaces (
                id, name, deleted, \"createdUser\", \"modifiedUser\", \"createdUserName\", \"modifiedUserName\",
                \"dateCreated\", \"dateModified\"
             ) VALUES (?, 'Agent Test Workspace', false, 'unit', 'unit', 'unit', 'unit', NOW(), NOW())",
            [self::WORKSPACE_ID]
        );
        $db->execute('DELETE FROM users WHERE id = ? OR email = ?', [$id, $email]);
        $db->execute(
            "INSERT INTO users (
                id, password, email, name, deleted,
                \"createdUser\", \"modifiedUser\", \"createdUserName\", \"modifiedUserName\",
                \"accountStatus\", \"failedLoginAttempts\", type
             ) VALUES (?, ?, ?, 'Agent Test Human', 0, ?, ?, 'testUser', 'testUser', 'Active', 0, 'human')",
            [$id, password_hash('unit-testing', PASSWORD_DEFAULT), $email, $id, $id]
        );
    }

    /**
     * Create a live project in the test workspace (no behaviors run).
     *
     * @param  string $id
     * @param  string $managerId
     * @return void
     */
    public static function ensureProject($id, $managerId)
    {
        self::deleteProject($id);
        \Phalcon\Di\Di::getDefault()->get('db')->execute(
            "INSERT INTO projects (
                id, name, \"shortCode\", type, status, \"projectManager\", \"workspaceId\", deleted,
                \"createdUser\", \"modifiedUser\", \"createdUserName\", \"modifiedUserName\"
             ) VALUES (?, 'Agent Test Project', ?, 'software', 'active', ?, ?, 0, 'unit', 'unit', 'unit', 'unit')",
            [$id, strtoupper(substr(md5($id), 0, 6)), $managerId, self::WORKSPACE_ID]
        );
    }

    /**
     * Hard-delete a test project and its memberships.
     *
     * @param  string $id
     * @return void
     */
    public static function deleteProject($id)
    {
        $db = \Phalcon\Di\Di::getDefault()->get('db');
        $db->execute('DELETE FROM memberships WHERE "projectId" = ?', [$id]);
        $db->execute('DELETE FROM projects WHERE id = ?', [$id]);
    }

    /**
     * Hard-delete a user and its role assignments.
     *
     * @param  string $id
     * @return void
     */
    public static function deleteUser($id)
    {
        $db = \Phalcon\Di\Di::getDefault()->get('db');
        $db->execute('DELETE FROM user_roles WHERE "userId" = ?', [$id]);
        $db->execute('DELETE FROM users WHERE id = ?', [$id]);
    }

    /**
     * Hard-delete the agents, agent users and role assignments the tests created.
     *
     * @return void
     */
    public static function purge()
    {
        $db = \Phalcon\Di\Di::getDefault()->get('db');
        $agentUsers = "SELECT id FROM users WHERE email LIKE 'unit-agent-%@gaia.test'";
        $db->execute("DELETE FROM user_roles WHERE \"userId\" IN ({$agentUsers})");
        $db->execute(
            "DELETE FROM agentcredentials WHERE \"agentId\" IN (SELECT id FROM agents WHERE \"userId\" IN ({$agentUsers}))"
        );
        $db->execute("DELETE FROM memberships WHERE \"userId\" IN ({$agentUsers})");
        $db->execute("DELETE FROM oauth_clients WHERE user_id IN ({$agentUsers})");
        $db->execute("DELETE FROM agents WHERE \"userId\" IN ({$agentUsers})");
        $db->execute("DELETE FROM users WHERE email LIKE 'unit-agent-%@gaia.test'");
    }
}
