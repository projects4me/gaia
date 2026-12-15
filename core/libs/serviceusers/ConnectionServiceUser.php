<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Serviceusers;

use Gaia\MVC\Models\User;

/**
 * Keeps a connection's service user (Integrations D-004, PP-017) in step with the connection: the users row of type
 * integration that the connection's changes are attributed to. It is named `<connection name> integration`, has no
 * usable password (a random secret that is hashed and never revealed), no role and no membership, and is
 * deactivated when its connection is deleted. Signing in as one is refused (AgentLoginGuard).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Serviceusers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectionServiceUser
{
    /**
     * Appended to the connection name.
     */
    public const NAME_SUFFIX = ' integration';

    /**
     * users.name length.
     */
    public const NAME_LENGTH = 50;

    /**
     * The address domain of a service user: `.invalid` is reserved (RFC 2606), so mail to it never leaves.
     */
    public const EMAIL_DOMAIN = 'integration.invalid';

    public const ACTIVE = 'Active';
    public const INACTIVE = 'Inactive';

    /**
     * The service user's name for a connection name, cut so the suffix always fits.
     *
     * @param  string $connectionName
     * @return string
     */
    public static function nameFor(string $connectionName): string
    {
        $room = self::NAME_LENGTH - mb_strlen(self::NAME_SUFFIX);

        return ltrim(rtrim(mb_substr(trim($connectionName), 0, $room)) . self::NAME_SUFFIX);
    }

    /**
     * The service user's address; unique because the id is.
     *
     * @param  string $userId
     * @return string
     */
    public static function emailFor(string $userId): string
    {
        return 'connection-' . $userId . '@' . self::EMAIL_DOMAIN;
    }

    /**
     * Create the service user with the given id, or rename it when it exists.
     *
     * @param  string $userId         The connection's serviceUserId
     * @param  string $connectionName
     * @return void
     * @throws \RuntimeException When the users row cannot be saved
     */
    public function provision(string $userId, string $connectionName): void
    {
        if ($userId === '') {
            throw new \RuntimeException('A connection needs a service user id.');
        }

        $user = $this->find($userId, true);
        if ($user !== null && (int) $user->deleted !== 0) {
            // Deleted through the user endpoint while its connection lives on: restore it, as its id is taken.
            $user->deleted = 0;
            $user->accountStatus = self::ACTIVE;
            $user->name = self::nameFor($connectionName);
            $this->save($user);
            return;
        }
        if ($user !== null) {
            $this->rename($user, $connectionName);
            return;
        }

        $user = new User();
        $user->id = $userId;
        $user->name = self::nameFor($connectionName);
        $user->email = self::emailFor($userId);
        $user->type = User::TYPE_INTEGRATION;
        $user->accountStatus = self::ACTIVE;
        // Hashed by encryptPasswordBehavior and never revealed: no usable password.
        $user->password = bin2hex(random_bytes(32));
        $this->save($user);
    }

    /**
     * Deactivate the service user of a deleted connection; its row stays so past changes keep their author.
     *
     * @param  string $userId
     * @return void
     * @throws \RuntimeException When the users row cannot be saved
     */
    public function deactivate(string $userId): void
    {
        $user = $userId === '' ? null : $this->find($userId);
        if ($user === null || strcasecmp((string) $user->accountStatus, self::INACTIVE) === 0) {
            return;
        }

        $user->accountStatus = self::INACTIVE;
        $this->save($user);
    }

    /**
     * @param  User   $user
     * @param  string $connectionName
     * @return void
     */
    private function rename(User $user, string $connectionName): void
    {
        $name = self::nameFor($connectionName);
        if ((string) $user->name === $name) {
            return;
        }

        $user->name = $name;
        $this->save($user);
    }

    /**
     * The service user with the id, live unless $withDeleted.
     *
     * @param  string $userId
     * @param  bool   $withDeleted
     * @return User|null
     */
    private function find(string $userId, bool $withDeleted = false): ?User
    {
        $user = User::findFirst([
            'conditions' => 'id = :id: AND type = :type:' . ($withDeleted ? '' : ' AND deleted = 0'),
            'bind' => ['id' => $userId, 'type' => User::TYPE_INTEGRATION],
        ]);

        return $user ?: null;
    }

    /**
     * @param  User $user
     * @return void
     * @throws \RuntimeException
     */
    private function save(User $user): void
    {
        if ($user->save()) {
            return;
        }

        $messages = [];
        foreach ($user->getMessages() as $message) {
            $messages[] = $message->getMessage();
        }
        throw new \RuntimeException('The service user of the connection could not be saved: ' . implode(' ', $messages));
    }
}
