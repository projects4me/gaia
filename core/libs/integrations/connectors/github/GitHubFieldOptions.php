<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\GitHub;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\FieldOption;

/**
 * The choices for the owner and repository inputs of the GitHub operations (Integrations D-025): the accounts and
 * repositories the connection's App installation can reach, read with the installation token from
 * GET /installation/repositories, page by page. The values are what the operations take: an owner's login and a
 * repository's name.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\GitHub
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class GitHubFieldOptions
{
    /**
     * GitHub's largest page.
     */
    public const PER_PAGE = 100;

    /**
     * Pages read at most (5,000 repositories); an installation with more lists the first ones.
     */
    public const MAX_PAGES = 50;

    private GitHubApi $api;
    private GitHubAppAuth $auth;

    public function __construct(GitHubApi $api, GitHubAppAuth $auth)
    {
        $this->api = $api;
        $this->auth = $auth;
    }

    /**
     * @param ConnectorConnection $connection
     * @param string $field GitHubConnector::FIELD_OWNER or FIELD_REPOSITORY
     * @param array<string, mixed> $context The owner chosen so far, for the repository field
     * @return FieldOption[] The owners by login, or the owner's repositories by name; empty for a repository without an owner
     * @throws ConnectorError
     */
    public function options(ConnectorConnection $connection, string $field, array $context): array
    {
        if ($field === GitHubConnector::FIELD_OWNER) {
            return $this->owners($this->repositories($connection));
        }
        if ($field !== GitHubConnector::FIELD_REPOSITORY) {
            throw ConnectorError::nonRetryable('The GitHub connector has no choices for ' . var_export($field, true) . '.');
        }
        $owner = $context[GitHubConnector::FIELD_OWNER] ?? null;
        if (!is_string($owner) || trim($owner) === '') {
            return [];
        }

        return $this->repositoriesOf(trim($owner), $this->repositories($connection));
    }

    /**
     * @param array[] $repositories
     * @return FieldOption[]
     */
    private function owners(array $repositories): array
    {
        $logins = [];
        foreach ($repositories as $repository) {
            $login = self::ownerLogin($repository);
            if ($login !== '') {
                $logins[$login] = true;
            }
        }
        $logins = array_keys($logins);
        sort($logins, SORT_STRING | SORT_FLAG_CASE);

        return array_map(function ($login) {
            return new FieldOption((string) $login, (string) $login);
        }, $logins);
    }

    /**
     * @param string $owner
     * @param array[] $repositories
     * @return FieldOption[]
     */
    private function repositoriesOf(string $owner, array $repositories): array
    {
        $names = [];
        foreach ($repositories as $repository) {
            $name = is_string($repository['name'] ?? null) ? trim($repository['name']) : '';
            if ($name !== '' && strcasecmp(self::ownerLogin($repository), $owner) === 0) {
                $names[$name] = true;
            }
        }
        $names = array_keys($names);
        sort($names, SORT_STRING | SORT_FLAG_CASE);

        return array_map(function ($name) {
            return new FieldOption((string) $name, (string) $name);
        }, $names);
    }

    private static function ownerLogin(array $repository): string
    {
        $login = $repository['owner']['login'] ?? null;

        return is_string($login) ? trim($login) : '';
    }

    /**
     * Every repository the installation can reach, up to MAX_PAGES pages; a short page is the last.
     *
     * @param ConnectorConnection $connection
     * @return array[]
     * @throws ConnectorError
     */
    private function repositories(ConnectorConnection $connection): array
    {
        $token = $this->auth->installationToken($connection);
        $all = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $response = $this->api->send('GET', '/installation/repositories?per_page=' . self::PER_PAGE . '&page=' . $page, $token);
            if (!$response->isSuccess()) {
                throw $this->api->failure($response, 'Listing the installation\'s repositories');
            }
            $repositories = $response->body()['repositories'] ?? [];
            $repositories = is_array($repositories) ? array_values(array_filter($repositories, 'is_array')) : [];
            $all = array_merge($all, $repositories);
            if (count($repositories) < self::PER_PAGE) {
                break;
            }
        }

        return $all;
    }
}
